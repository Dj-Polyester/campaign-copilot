<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

api('drafts', ['brief' => 'invalid copy'], 422);
verify($db->query('SELECT count(*) FROM campaign_drafts')->fetchColumn() === 0, 'Rejected model output persisted');
$id = api('drafts', ['brief' => 'repair copy'])['draft'];
$stmt = $db->prepare('SELECT proposal FROM campaign_drafts WHERE id=?');
$stmt->execute([$id]);
verify(json_decode($stmt->fetchColumn(), true)['subject'] === 'Yeni sezonu keşfet', 'Wrong corrected proposal persisted');
