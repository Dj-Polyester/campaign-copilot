<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

approveDraft(api('drafts', ['brief' => 'Tüm kullanıcılara yeni sezon mesajı gönder.'])['draft']);
verify((int)$db->query("SELECT count(*) FROM delivery.jobs WHERE status='pending'")->fetchColumn() === 11, 'Wrong queued count');
// An unavailable SMS clock must defer SMS without blocking the email channel.
$db->exec("UPDATE delivery.channel_clock SET last_attempt=now()+interval '1 minute' WHERE channel='sms'");
verify(!deliver($worker,$provider,'sms') && deliver($worker,$provider,'email'), 'Channel clocks not independent');
verify($db->query("SELECT DISTINCT channel FROM delivery.jobs WHERE status='sent'")->fetchAll(PDO::FETCH_COLUMN) === ['email'], 'Wrong channel advanced');
