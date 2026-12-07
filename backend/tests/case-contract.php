<?php
declare(strict_types=1);

require_once __DIR__ . '/MockLLM.php';
require_once __DIR__ . '/../ResponseSchema.php';
require_once __DIR__ . '/../Delivery.php';

// Report every assertion reached, including the one that stops a failed flow.
$passedChecks = $totalChecks = 0;
register_shutdown_function(static function () use (&$passedChecks, &$totalChecks): void {
    echo "Kampanya sözleşmesi: $passedChecks/$totalChecks\n";
});

/** Stop the suite with the acceptance criterion that failed. */
function verify(bool $passed, string $criterion): void
{
    global $passedChecks, $totalChecks;
    $totalChecks++;
    if (!$passed) throw new RuntimeException($criterion);
    $passedChecks++;
}

$db = new PDO(getenv('PG_DSN'), getenv('PGUSER'), getenv('PGPASSWORD'));
$brief = "Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun.";
$response = (new MockLLM())->generate($brief);
$proposal = json_decode(json_encode($response, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
validateCampaignResponse($proposal);
verify(str_contains($proposal->subject, '%30') && str_contains($proposal->message, '%30'), 'Discount missing');

// Probe the full response envelope separately from the segment compiler.
foreach (['missing', 'extra', 'raw'] as $mutation) {
    $invalid = clone $proposal;
    if ($mutation === 'missing') unset($invalid->subject);
    if ($mutation === 'extra') $invalid->unexpected = true;
    if ($mutation === 'raw') $invalid->segment = 'SELECT * FROM users';
    try {
        validateCampaignResponse($invalid);
    } catch (InvalidArgumentException) {
        verify(true, "Rejected $mutation");
        continue;
    }
    verify(false, "Accepted an invalid response: $mutation");
}

// Create recent, expired, purchased and other-city examples relative to the test clock.
$db->beginTransaction();
try {
    $db->exec("UPDATE user_events SET occurred_at = now() - interval '60 days'");
    $db->exec("INSERT INTO user_events(transaction_id,user_id,product_id,event_type,occurred_at)
        SELECT gen_random_uuid(), user_id, 201, event_type, now() - age
        FROM (VALUES (101,'cart_added',interval '1 day'), (102,'cart_added',interval '1 day'),
            (103,'cart_added',interval '2 days'), (103,'purchase_completed',interval '1 day'),
            (108,'cart_added',interval '31 days')) AS fixture(user_id,event_type,age)");
    [$sql, $params] = (new SelectQuery($db))->compileSelect(json_encode($response['segment'], JSON_THROW_ON_ERROR));
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    verify($stmt->fetchAll(PDO::FETCH_COLUMN) === [101], 'Incorrect city, purchase or time window');
} finally {
    $db->rollBack();
}

// Isolate the retry path from random choices and measure deadlines using PostgreSQL's clock.
// The web-flow suite leaves completed mock receipts in this disposable database.
$db->exec('TRUNCATE delivery.mock_inbox, delivery.jobs');
$worker = new Delivery($db);
$provider = new MockProvider($db);
$segment = $response['segment'];
$segment['where'] = ['column' => 'users.id', 'op' => '=', 'value' => 107];
$campaign = $worker->enqueue('Subject', 'Message', json_encode($segment, JSON_THROW_ON_ERROR))['campaign_id'];
foreach ([1, 2, 4, null] as $index => $delay) {
    $roll = $index % 2 === 0 ? 1 : 3;
    $expectedCode = $roll === 1 ? 429 : 503;
    // Exercise the actual provider branches on each attempt.
    $send = static function (array $job) use ($provider, $roll, $expectedCode): int {
        $code = $provider($job, $roll);
        verify($code === $expectedCode, 'Unexpected provider code');
        return $code;
    };
    $before = $db->query('SELECT clock_timestamp()')->fetchColumn();
    verify($worker->processOne('sms', $send), 'Due retry was not processed');
    $stmt = $db->prepare("SELECT attempts, status, available_at >= CAST(? AS timestamptz) + make_interval(secs => CAST(? AS int)) AS after_min,
        available_at <= clock_timestamp() + make_interval(secs => CAST(? AS int)) AS before_max
        FROM delivery.jobs WHERE campaign_id=?");
    $stmt->execute([$before, $delay ?? 0, $delay ?? 0, $campaign]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);
    verify($job['attempts'] === $index + 1, 'Wrong attempt number');
    verify($job['status'] === ($delay === null ? 'failed' : 'pending'), 'Wrong retry status');
    if ($delay !== null) {
        verify($job['after_min'] && $job['before_max'], 'Wrong backoff deadline');
        verify(!$worker->processOne('sms', $send), 'Worker ignored backoff');
        // Advance the fixture deadline instead of sleeping through each backoff.
        $db->prepare("UPDATE delivery.jobs SET available_at=now() WHERE campaign_id=?")->execute([$campaign]);
        $db->exec("UPDATE delivery.channel_clock SET last_attempt='-infinity' WHERE channel='sms'");
    }
}
verify(!$worker->processOne('sms', $send), 'Failed job was retried');
verify((int)$db->query('SELECT count(*) FROM delivery.mock_inbox')->fetchColumn() === 0, 'Failed delivery recorded');

// Force the delayed success branch and verify its durable receipt.
$worker->enqueue('Subject', 'Delayed message', json_encode($segment, JSON_THROW_ON_ERROR));
$db->exec("UPDATE delivery.channel_clock SET last_attempt='-infinity' WHERE channel='sms'");
$start = hrtime(true);
verify($worker->processOne('sms', static fn(array $job): int => $provider($job, 4)), 'Delayed job missing');
verify(hrtime(true) - $start >= 50000000, 'Missing simulated delay');
verify($db->query('SELECT message FROM delivery.mock_inbox')->fetchColumn() === 'Delayed message', 'Missing delayed receipt');
