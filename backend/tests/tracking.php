<?php
declare(strict_types=1);
// Compare health, delivery metrics and the final event after dispatch.
require_once __DIR__ . '/support.php';
$draft = api('drafts', ['brief' => CITY_BRIEF])['draft'];
$id = approveDraft($draft)['campaign'];
verify(api('health')['status'] === 'ok', 'Health check failed');
deliver($worker, $provider, 'sms');
deliver($worker, $provider, 'email');
$channels = api('metrics')['channels'];
verify(array_column($channels, 'channel') === ['email','sms'], 'Missing metrics');
foreach ($channels as $row) verify($row['total'] === 1 && $row['attempts'] === 1 && $row['status'] === 'sent', 'Incorrect channel metrics');
$stream = api("campaigns/$id/events", stream: true);
verify(str_contains($stream, 'event: progress') && str_contains($stream, '"done":true'), 'Incomplete event stream');
