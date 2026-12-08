<?php
declare(strict_types=1);
// Revoke SMS permission after approval and check the provider receipts.
require_once __DIR__ . '/support.php';
$draft = api('drafts', ['brief' => CITY_BRIEF])['draft'];
$rows = api("drafts/$draft/recipients")['rows'];
verify(array_column($rows, 'id') === [102, 107], 'Wrong eligible users');
approveDraft($draft);
$db->exec('UPDATE users SET sms_consent=false WHERE id=107');
deliver($worker, $provider, 'sms');
deliver($worker, $provider, 'email');
verify($db->query('SELECT recipient FROM delivery.mock_inbox')->fetchAll(PDO::FETCH_COLUMN) === ['user102@example.test'], 'Revoked recipient was contacted');
