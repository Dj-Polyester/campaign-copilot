<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

approveDraft(api('drafts', ['brief' => CITY_BRIEF])['draft'], 'Konu {{first_name}}');
$rows = $db->query('SELECT subject,message FROM delivery.jobs ORDER BY user_id')->fetchAll(PDO::FETCH_NUM);
verify($rows === [['Konu Can','E-posta Ay'],[null,'SMS Bora']], 'Unexpected persisted personalization');
