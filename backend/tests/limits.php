<?php
declare(strict_types=1);
// Submit boundary and over-limit Unicode templates through the approval endpoint.
require_once __DIR__ . '/support.php';
$draft = api('drafts', ['brief' => CITY_BRIEF])['draft'];
approveDraft($draft, str_repeat('ş', 81), status: 422);
approveDraft($draft, sms: str_repeat('😀', 161), status: 422);
verify(isset(approveDraft($draft, str_repeat('ş', 80), str_repeat('😀', 160))['campaign']), 'Boundary rejected');
