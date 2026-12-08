<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

approveDraft(api('drafts', ['brief' => CITY_BRIEF])['draft']);
deliver($worker,$provider,'sms');
$expected = $db->query('SELECT channel,status,count(*) AS total,sum(attempts) AS attempts FROM delivery.jobs GROUP BY channel,status ORDER BY channel,status')->fetchAll(PDO::FETCH_ASSOC);
verify(count($expected) === 2 && $expected === api('metrics')['channels'], 'Metrics differ from stored job state');
