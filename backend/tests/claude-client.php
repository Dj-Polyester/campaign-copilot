<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/ClaudeClient.php';
require_once dirname(__DIR__) . '/ResponseSchema.php';

/** Fail the contract test when the observed API behavior differs from the expectation. */
function expectClaude(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

if (PHP_SAPI === 'cli-server') {
    // This local fixture validates the outgoing Messages request before replying as Anthropic.
    if ($_SERVER['REQUEST_URI'] === '/ready') return;
    $request = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    expectClaude($_SERVER['REQUEST_URI'] === '/v1/messages' && $_SERVER['REQUEST_METHOD'] === 'POST', 'Wrong endpoint');
    expectClaude($_SERVER['HTTP_X_API_KEY'] === 'fixture-key' && $_SERVER['HTTP_ANTHROPIC_VERSION'] === 'fixture-version', 'Wrong headers');
    expectClaude($request['max_tokens'] === 723, 'Wrong token limit');
    expectClaude($request['model'] === 'fixture-model' && str_contains($request['system'], 'users.sms_consent'), 'Missing model or DSL');
    expectClaude($request['tool_choice']['name'] === $request['tools'][0]['name'], 'Wrong tool');
    $brief = $request['messages'][0]['content'];
    if ($brief === 'auth') { http_response_code(401); return; }
    require_once __DIR__ . '/MockLLM.php';
    $proposal = (new MockLLM())->generate('Tüm kullanıcılara yeni sezon mesajı gönder.');
    echo json_encode(['stop_reason' => $brief === 'partial' ? 'max_tokens' : 'tool_use',
        'content' => [['type' => 'tool_use', 'name' => 'propose_campaign', 'input' => $proposal]]], JSON_THROW_ON_ERROR);
    return;
}

// Run the production client against an ephemeral local HTTP server with synthetic credentials.
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open(['php', '-S', $address, __FILE__], [0 => ['file','/dev/null','r'],
    1 => ['file','/dev/null','w'], 2 => ['file','/dev/null','w']], $pipes);
$cases = ['missing', 'missing-model', 'auth', 'partial', 'valid'];
$passed = 0;
try {
    for ($i = 0; $i < 100 && @file_get_contents("http://$address/ready") === false; $i++) usleep(20000);
    // Use synthetic settings and verify that the client forwards them to the local fixture.
    putenv("ANTHROPIC_MESSAGES_URL=http://$address/v1/messages");
    putenv('ANTHROPIC_API_VERSION=fixture-version');
    putenv('ANTHROPIC_MAX_TOKENS=723');
    putenv('ANTHROPIC_TIMEOUT_SECONDS=5');
    $client = new ClaudeClient();
    foreach ($cases as $brief) {
        // Removing the configured model must not silently select a built-in fallback.
        putenv($brief === 'missing-model' ? 'ANTHROPIC_MODEL' : 'ANTHROPIC_MODEL=fixture-model');
        putenv($brief === 'missing' ? 'ANTHROPIC_API_KEY' : 'ANTHROPIC_API_KEY=fixture-key');
        try {
            $proposal = (object)$client->generate($brief);
            expectClaude($brief === 'valid', "Unexpected success: $brief");
            validateCampaignResponse($proposal);
        } catch (ClaudeException $e) {
            $expected = ['missing' => 'ANTHROPIC_API_KEY', 'missing-model' => 'ANTHROPIC_MODEL', 'auth' => 'reddedildi', 'partial' => 'tam bir'];
            expectClaude(isset($expected[$brief]) && str_contains($e->getMessage(), $expected[$brief]), "Wrong error: $brief");
        }
        $passed++;
    }
} finally {
    printf("Claude istemcisi: %d/%d\n", $passed, count($cases));
    proc_terminate($server);
    proc_close($server);
}
