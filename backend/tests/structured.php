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
    expectClaude($request['model'] === 'fixture-model', 'Wrong model');
    expectClaude($request['tool_choice']['name'] === $request['tools'][0]['name'], 'Wrong tool');
    // Verify that the request preserves every segment rule, including recursive references.
    $schema = $request['tools'][0]['input_schema'];
    $segment = json_decode(file_get_contents(dirname(__DIR__) . '/segment-query.schema.json'), true, flags: JSON_THROW_ON_ERROR);
    expectClaude($schema['$defs'] === $segment['$defs'], 'Missing or changed segment definitions');
    unset($segment['$schema'], $segment['$defs']);
    expectClaude($schema['properties']['segment'] === $segment, 'Wrong segment entry point');
    $content = $request['messages'][0]['content'];
    $feedback = is_array($content) ? $content[1]['text'] : null;
    $brief = is_array($content) ? $content[0]['text'] : $content;
    if ($brief === 'auth') { http_response_code(401); return; }
    require_once __DIR__ . '/MockLLM.php';
    $proposal = (new MockLLM())->generate('Tüm kullanıcılara yeni sezon mesajı gönder.');
    if (in_array($brief, ['repair', 'exhaust'], true)) {
        if ($feedback !== null) {
            expectClaude(str_contains($feedback, 'invalid_column') && (str_contains($feedback, 'Segment schema') || str_contains($feedback, 'Campaign response')),
                'The correction request is missing the rejected output or error');
        }
        if ($feedback === null || $brief === 'exhaust') {
            $proposal['segment']['where'] = ['column' => 'invalid_column'];
        }
    }
    if ($request['stream'] ?? false) {
        expectClaude($request['tools'][0]['eager_input_streaming'] === true, 'Tool parameters must stream eagerly');
        header('Content-Type: text/event-stream');
        $proposal['subject'] = 'Konu "özel"';
        $proposal['message'] = "Merhaba 😀\n{{first_name}}";
        // Wait for the consumer to see partial copy before sending the remainder.
        $send = static function (array $event): void {
            echo 'data: ' . json_encode($event, JSON_THROW_ON_ERROR) . "\n\n";
            flush();
        };
        $send(['type'=>'content_block_start', 'index'=>0, 'content_block'=>['type'=>'tool_use','name'=>'propose_campaign']]);
        $json = json_encode($proposal, JSON_THROW_ON_ERROR);
        foreach (str_split($json) as $byte) {
            $send(['type'=>'content_block_delta', 'index'=>0, 'delta'=>['type'=>'input_json_delta','partial_json'=>$byte]]);
            if ($byte === 'M' && $brief === 'stream') {
                for ($i = 0; $i < 100 && !file_exists(getenv('STREAM_MARKER')); $i++) usleep(10000);
                expectClaude(file_exists(getenv('STREAM_MARKER')), 'Copy was buffered until completion');
            }
        }
        if ($brief === 'truncated-stream') return;
        $send(['type'=>'content_block_stop', 'index'=>0]);
        $send(['type'=>'message_delta', 'delta'=>['stop_reason'=>'tool_use']]);
        $send(['type'=>'message_stop']);
        return;
    }
    echo json_encode(['stop_reason' => $brief === 'partial' ? 'max_tokens' : 'tool_use',
        'content' => [['type' => 'tool_use', 'name' => 'propose_campaign', 'input' => $proposal]]], JSON_THROW_ON_ERROR);
    return;
}

// Run the production client against an ephemeral local HTTP server with synthetic credentials.
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$marker = sys_get_temp_dir() . '/stream-' . bin2hex(random_bytes(12));
putenv("STREAM_MARKER=$marker");
$server = proc_open(['php', '-d', 'output_buffering=0', '-S', $address, __FILE__], [0 => ['file','/dev/null','r'],
    1 => ['file','/dev/null','w'], 2 => ['file','/dev/null','w']], $pipes);
$cases = ['missing', 'missing-model', 'auth', 'partial', 'valid', 'stream', 'rejected-segment-stream', 'truncated-stream'];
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
            $copy = ['subject'=>'', 'message'=>''];
            $onContent = static function (string $field, string $part) use (&$copy, $marker): void {
                $copy[$field] .= $part;
                if ($field === 'message') touch($marker);
            };
            $streaming = str_contains($brief, 'stream');
            $segmentPreview = null;
            $onSegment = static function (stdClass $segment) use (&$segmentPreview, $brief): void {
                if ($brief === 'rejected-segment-stream') throw new InvalidArgumentException('Segment schema rejected');
                $segmentPreview = $segment;
            };
            $proposal = (object)$client->generate($brief, $streaming ? $onContent : null, $onSegment, $failedOutput);
            if ($streaming) {
                expectClaude($segmentPreview == $proposal->segment, 'Missing segment preview');
                expectClaude($copy === ['subject'=>$proposal->subject, 'message'=>$proposal->message], 'Corrupt streamed copy');
            }
            expectClaude(in_array($brief, ['valid','stream'], true), "Unexpected success: $brief");
            validateCampaignResponse($proposal);
        } catch (InvalidArgumentException $e) {
            // A rejected preview must retain the actual segment before any copy arrives.
            expectClaude($brief === 'rejected-segment-stream' && str_contains($failedOutput['partial'], '"from":"users"')
                && !str_contains($failedOutput['partial'], '"subject"'), 'Missing partial segment diagnostic');
        } catch (ClaudeException $e) {
            if ($brief === 'partial') expectClaude(isset($failedOutput['incomplete'][0]->input->segment), 'Missing tool input');
            if ($brief === 'truncated-stream') expectClaude(isset($failedOutput['partial']), 'Missing stream diagnostic');
            $expected = ['missing' => 'ANTHROPIC_API_KEY', 'missing-model' => 'ANTHROPIC_MODEL', 'auth' => 'reddedildi', 'partial' => 'tam bir', 'truncated-stream' => 'tamamlanamadı'];
            expectClaude(isset($expected[$brief]) && str_contains($e->getMessage(), $expected[$brief]), "Wrong error: $brief");
        }
        $passed++;
    }
    // Exercise the production draft endpoint against this HTTP fixture, without real credentials.
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $studio = stream_socket_get_name($socket, false);
    fclose($socket);
    $log = tmpfile();
    putenv('CLAUDE_DRAFT_MAX_ATTEMPTS=3');
    $web = proc_open(['php','-d','output_buffering=0','-S',$studio,'-t','/web',dirname(__DIR__) . '/web.php'],
        [0 => ['file','/dev/null','r'], 1 => ['file','/dev/null','w'], 2 => $log], $pipes);
    try {
        for ($i = 0; $i < 100 && @file_get_contents("http://$studio/api/health") === false; $i++) usleep(20000);
        foreach (['text/event-stream', 'application/json'] as $accept) {
            foreach (['repair', 'exhaust'] as $brief) {
                $cases[] = "$accept $brief";
                $request = stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
                    'header' => "Content-Type: application/json\r\nAccept: $accept",
                    'content' => json_encode(['brief' => $brief])]]);
                $offset = fstat($log)['size'];
                $body = file_get_contents("http://$studio/api/drafts", false, $request);
                $success = $brief === 'repair';
                $retries = $success ? 1 : 2;
                if ($accept === 'text/event-stream') {
                    expectClaude(substr_count($body, 'event: retry') === $retries &&
                        str_contains($body, $success ? 'event: ready' : 'event: failure'), 'Incorrect stream retry outcome');
                } else {
                    $result = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                    expectClaude($success ? isset($result['draft']) : str_starts_with($result['code'], 'ERR-'),
                        'Incorrect JSON retry outcome');
                }
                fseek($log, $offset);
                $entries = stream_get_contents($log);
                expectClaude(substr_count($entries, '[Claude feedback ') === $retries && str_contains($entries, 'invalid_column'),
                    'Missing correction diagnostic or unexpected attempt count');
                $passed++;
            }
        }
    } finally {
        proc_terminate($web);
        proc_close($web);
        fclose($log);
    }
} finally {
    printf("Claude istemcisi: %d/%d\n", $passed, count($cases));
    proc_terminate($server);
    proc_close($server);
    if (is_file($marker)) unlink($marker);
}
