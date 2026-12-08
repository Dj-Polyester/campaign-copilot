<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

$draft = api('drafts', ['brief' => 'Tüm kullanıcılara yeni sezon mesajı gönder.'])['draft'];
approveDraft($draft);
foreach (['sms','email'] as $channel) {
    // The channel clock can briefly defer the next queued job.
    $remaining = $db->prepare("SELECT count(*) FROM delivery.jobs WHERE status='pending' AND channel=?");
    do {
        deliver($worker, $provider, $channel);
        $remaining->execute([$channel]);
        usleep(11000);
    } while ($remaining->fetchColumn() > 0);
}
$count = $db->query("SELECT count(*) FROM delivery.mock_inbox")->fetchColumn();
$invalid = $db->query("SELECT count(*) FROM delivery.mock_inbox i JOIN delivery.jobs j ON j.id=i.job_id
    JOIN users u ON u.id=j.user_id WHERE (j.channel='sms' AND NOT u.sms_consent) OR (j.channel='email' AND NOT u.email_consent)")->fetchColumn();
verify($count === 11 && $invalid === 0, 'Unexpected receipt count or unauthorized receipt');
