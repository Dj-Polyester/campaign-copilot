<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

$draft = api('drafts', ['brief' => CITY_BRIEF])['draft'];
$id = approveDraft($draft)['campaign'];
verify(approveDraft($draft)['campaign'] === $id, 'Duplicate approval');
$worker->processOne('sms', static fn() => 429);
$row = $db->query("SELECT attempts,status,available_at > now() AS deferred FROM delivery.jobs WHERE channel='sms'")->fetch();
verify($row['attempts'] === 1 && $row['deferred'] && $row['status'] === 'pending', 'Retry deadline not stored');
$db->exec("UPDATE delivery.jobs SET available_at=now(); UPDATE delivery.channel_clock SET last_attempt='-infinity'");
deliver($worker,$provider,'sms');
verify(!deliver($worker,$provider,'sms'), 'Completed job remained available');
verify($db->query('SELECT count(*) FROM delivery.jobs')->fetchColumn() === 2 &&
    $db->query('SELECT count(*) FROM delivery.mock_inbox')->fetchColumn() === 1, 'Duplicate persisted job or receipt');
