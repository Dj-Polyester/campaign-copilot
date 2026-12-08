<?php
declare(strict_types=1);
require_once __DIR__ . '/support.php';
$response = (new MockLLM())->generate(CITY_BRIEF);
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

// Replaying the same approval must not enqueue the campaign twice.
$draft = api('drafts', ['brief' => CITY_BRIEF])['draft'];
verify(approveDraft($draft)['campaign'] === approveDraft($draft)['campaign'], 'Duplicate approval created a campaign');
