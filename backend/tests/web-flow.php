<?php
declare(strict_types=1);

require_once __DIR__ . '/../Delivery.php';

// Report every assertion reached, including the one that stops a failed flow.
$passedChecks = $totalChecks = 0;
register_shutdown_function(static function () use (&$passedChecks, &$totalChecks): void {
    echo "Web akışı: $passedChecks/$totalChecks\n";
});

/** Fail the web flow test with the supplied diagnostic when a condition is false. */
function check(bool $ok, string $label): void
{
    global $passedChecks, $totalChecks;
    $totalChecks++;
    if (!$ok) throw new RuntimeException($label);
    $passedChecks++;
}

/** Send a test HTTP request, verify its status, and return the raw response body. */
function httpCall(string $url, ?array $body = null, int $expected = 200): string
{
    $context = stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'header' => "Content-Type: application/json\r\nConnection: close\r\n",
        'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        'ignore_errors' => true, 'timeout' => 10,
    ]]);
    $data = file_get_contents($url, false, $context);
    check(str_contains($http_response_header[0] ?? '', " $expected "), "$url expected $expected: $data");
    return $data;
}

/** Extract and decode the JSON payloads of all SSE frames with the specified event name. */
function events(string $sse, string $name): array
{
    preg_match_all('/^event: ' . $name . '\ndata: (.+)$/m', $sse, $hits);
    return array_map(fn($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $hits[1]);
}

$db = new PDO(getenv('PG_DSN'), getenv('PGUSER'), getenv('PGPASSWORD'));
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open(['php','-d','output_buffering=0','-S',$address,'-t','/web','/app/tests/router.php'],
    [0 => ['file','/dev/null','r'], 1 => ['file','/dev/null','w'], 2 => ['file','/dev/null','w']], $pipes);
$base = 'http://' . $address;
try {
    for ($i = 0; $i < 60 && !@file_get_contents($base . '/api/health'); $i++) usleep(50000);
    // Confirm the running API reports its dependencies and works without a model credential.
    check(!getenv('ANTHROPIC_API_KEY'), 'The mock suite must run without a Claude API key');
    $health = json_decode(httpCall($base . '/api/health'), true);
    check($health === ['status' => 'ok', 'model' => 'MockLLM', 'provider' => 'mock'], 'Unexpected health response');
    check(str_contains(httpCall($base . '/'), 'Kampanya stüdyosu'), 'Vue UI missing');
    httpCall($base . '/api/drafts', ['brief' => 'Desteklenmeyen kitle'], 422);
    $brief = "Ankara'daki kullanıcılara yeni sezon mesajı gönder.";
    $stream = httpCall($base . '/api/drafts', ['brief' => $brief]);
    $audience = events($stream, 'audience')[0]['audience'];
    check($audience['matched'] === 2 && $audience['reachable'] === 2, 'Unexpected fixture audience');
    check(count(events($stream, 'content')) > 2, 'Missing content stream');
    $draft = events($stream, 'ready')[0]['draft'];
    check((int)$db->query('SELECT count(*) FROM delivery.jobs')->fetchColumn() === 0, 'Queued before approval');
    $approve = $base . '/api/drafts/' . $draft . '/approve';
    $edited = ['subject' => 'Yeni konu', 'sms' => 'SMS {{first_name}}', 'email' => 'E-posta {{last_name}}'];
    httpCall($approve, array_merge($edited, ['sms' => str_repeat('a', 161)]), 422);
    // Check the separate subject limit before accepting the valid edits.
    httpCall($approve, array_merge($edited, ['subject' => str_repeat('ş', 81)]), 422);
    $campaign = json_decode(httpCall($approve, $edited), true)['campaign'];
    check(json_decode(httpCall($approve, $edited), true)['campaign'] === $campaign, 'Repeated approval');
    check((int)$db->query('SELECT count(*) FROM delivery.jobs')->fetchColumn() === 2, 'Wrong queue size');
    $jobUrl = "$base/api/campaigns/$campaign/jobs";
    check(json_decode(httpCall($jobUrl), true)['rows'] === [], 'Pending jobs listed as delivered');
    $worker = new Delivery($db);
    $mock = new MockProvider($db);
    foreach (['sms','email'] as $channel) {
        check($worker->processOne($channel, fn($job) => $mock($job, 100)), 'Worker did not send');
    }
    $messages = $db->query('SELECT message FROM delivery.mock_inbox ORDER BY message')->fetchAll(PDO::FETCH_COLUMN);
    check($messages === ['E-posta Ay','SMS Bora'], 'Edits/personalization lost');
    $jobs = json_decode(httpCall("$base/api/campaigns/$campaign/jobs"), true)['rows'];
    check(count($jobs) === 2 && !array_key_exists('status', $jobs[0]), 'Missing joined deliveries');
    foreach ($jobs as $job) {
        check($job['campaign_id'] === $campaign && isset($job['first_name'], $job['last_name']), 'Wrong delivery recipient');
    }
    foreach (['users', 'products', 'user_events', 'campaigns'] as $table) {
        $records = json_decode(httpCall("$base/api/tables/$table"), true);
        check(isset($records['rows'][0]['id'], $records['hasMore']), "Missing records for $table");
    }
    httpCall("$base/api/tables/jobs", null, 404);
    httpCall("$base/api/tables/users?page=0", null, 422);
    $snapshot = events(httpCall("$base/api/campaigns/$campaign/events"), 'progress')[0];
    check($snapshot['done'] && $snapshot['brief'] === $brief, 'Dashboard not complete');
    // Confirm both channels report the actual job and provider attempt counts.
    $metrics = json_decode(httpCall($base . '/api/metrics'), true)['channels'];
    check(array_column($metrics, 'channel') === ['email', 'sms'], 'Missing channel metrics');
    foreach ($metrics as $row) {
        check($row['status'] === 'sent' && (int)$row['total'] === 1 && (int)$row['attempts'] === 1, 'Incorrect metrics');
    }
    foreach (['failed', 'skipped'] as $state) {
        $db->prepare('UPDATE delivery.jobs SET status=? WHERE id=?')->execute([$state, $jobs[0]['id']]);
        $visible = json_decode(httpCall($jobUrl), true)['rows'];
        check(array_column($visible, 'id') === [$jobs[1]['id']], 'Undelivered recipient listed');
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
