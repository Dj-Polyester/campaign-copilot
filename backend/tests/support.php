<?php
declare(strict_types=1);
require_once __DIR__ . '/../Delivery.php';
require_once __DIR__ . '/MockLLM.php';

const CITY_BRIEF = "Ankara'daki kullanıcılara yeni sezon mesajı gönder.";

/** Fail a case with a diagnostic retained by the test runner. */
function verify(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

/** Call the isolated studio, preserving status checks for negative cases. */
function api(string $path, ?array $body = null, int $status = 200, bool $stream = false): mixed
{
    $context = stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'header' => "Content-Type: application/json\r\nAccept: " . ($stream ? 'text/event-stream' : 'application/json'),
        'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        'ignore_errors' => true, 'timeout' => 15,
    ]]);
    $raw = file_get_contents('http://127.0.0.1:8080/api/' . $path, false, $context);
    verify(str_contains(http_get_last_response_headers()[0], " $status "), "Unexpected status for $path: $raw");
    return $stream ? $raw : json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
}

/** Submit editable templates for the selected draft. */
function approveDraft(string $draft, string $subject = 'Merhaba', string $sms = 'SMS {{first_name}}', string $email = 'E-posta {{last_name}}', int $status = 200): array
{
    return api("drafts/$draft/approve", compact('subject', 'sms', 'email'), $status);
}

/** Process a single due job using a deterministic successful provider response. */
function deliver(Delivery $worker, MockProvider $provider, string $channel): bool
{
    return $worker->processOne($channel, static fn(array $job) => $provider($job, 100));
}

$db = new PDO(getenv('PG_DSN'), getenv('PGUSER'), getenv('PGPASSWORD'));
$worker = new Delivery($db);
$provider = new MockProvider($db);
