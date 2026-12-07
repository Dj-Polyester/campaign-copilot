<?php
declare(strict_types=1);
require_once __DIR__ . '/MockLLM.php';

// Only the test server injects the deterministic model into the real HTTP routes.
$campaignModel = new MockLLM();
return require dirname(__DIR__) . '/web.php';
