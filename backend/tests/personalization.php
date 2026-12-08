<?php
declare(strict_types=1);
// Check the delivered message for both recipients after expanding their names.
require_once __DIR__ . '/support.php';
$draft = api('drafts', ['brief' => CITY_BRIEF])['draft'];
approveDraft($draft);
deliver($worker, $provider, 'sms');
deliver($worker, $provider, 'email');
verify($db->query('SELECT message FROM delivery.mock_inbox ORDER BY message')->fetchAll(PDO::FETCH_COLUMN) === ['E-posta Ay','SMS Bora'], 'Wrong recipient substitution');
