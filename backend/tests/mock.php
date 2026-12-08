<?php
declare(strict_types=1);
// Generate a deterministic campaign with no API credentials.
require_once __DIR__ . '/support.php';
verify(!getenv('ANTHROPIC_API_KEY'), 'Expected a keyless environment');
$proposal = api('drafts', ['brief' => CITY_BRIEF])['proposal'];
verify($proposal['segment']['where']['value'] === 'Ankara' && $proposal['subject'] === 'Yeni sezonu keşfet', 'Unexpected mock response');
