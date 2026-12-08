<?php
declare(strict_types=1);
// Use the test container's PDO connection to check durable application state.
require_once 'support.php';

$segment = (new MockLLM())->generate(CITY_BRIEF)['segment'];
[$sql, $params] = (new SelectQuery($db))->compileSelect(json_encode($segment, JSON_THROW_ON_ERROR));
$stmt = $db->prepare($sql);
$stmt->execute($params);
$ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
sort($ids);
verify($ids === [102,107], 'Compiled segment selected the wrong database rows');
