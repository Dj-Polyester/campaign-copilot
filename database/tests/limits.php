<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

$id = approveDraft(api('drafts', ['brief' => CITY_BRIEF])['draft'])['campaign'];
foreach ([['sms','message',160], ['email','subject',80]] as [$channel, $field, $limit]) {
    $set = $db->prepare("UPDATE delivery.jobs SET $field=? WHERE campaign_id=? AND channel=?");
    $set->execute([str_repeat('😀', $limit), $id, $channel]);
    try {
        $set->execute([str_repeat('😀', $limit + 1), $id, $channel]);
    } catch (PDOException $e) {
        verify($e->getCode() === '23514', 'Expected a length check violation');
        continue;
    }
    throw new RuntimeException('Overlong value persisted');
}
