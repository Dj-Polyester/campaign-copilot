<?php
declare(strict_types=1);
// Measure dispatch separately from approval and check both channel clocks.
require_once __DIR__ . '/support.php';
$draft = api('drafts', ['brief' => 'Tüm kullanıcılara yeni sezon mesajı gönder.'])['draft'];
approveDraft($draft);
verify((int)$db->query('SELECT count(*) FROM delivery.mock_inbox')->fetchColumn() === 0, 'Approval delivered synchronously');
// Process several due jobs on both channels and measure actual provider calls.
foreach (['sms', 'email'] as $channel) {
    $times = [];
    $deadline = microtime(true) + 3;
    while (count($times) < 3 && microtime(true) < $deadline) {
        $worker->processOne($channel, static function (array $job) use (&$times, $provider): int {
            $times[] = hrtime(true);
            return $provider($job, 100);
        });
    }
    verify(count($times) === 3, 'Expected three calls per channel');
    for ($i = 1; $i < count($times); $i++) verify($times[$i] - $times[$i-1] >= 10000000, 'Channel exceeded 100 attempts/s');
}
