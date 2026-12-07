<?php
declare(strict_types=1);

/** An upstream or configuration error with a message suitable for the studio. */
final class ClaudeException extends RuntimeException {}

final class ClaudeClient
{
    /** Read a required configuration value without exposing its contents in diagnostics. */
    private static function setting(string $name): string
    {
        $value = trim((string)getenv($name));
        if ($value === '' || strpbrk($value, "\r\n") !== false) {
            throw new ClaudeException("Claude için .env dosyasında $name ayarını kontrol edin.");
        }
        return $value;
    }

    /** Require a positive integer for token and timeout settings. */
    private static function positiveInteger(string $name): int
    {
        $value = filter_var(self::setting($name), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) throw new ClaudeException("$name pozitif bir tam sayı olmalıdır.");
        return $value;
    }

    /** Request one structured campaign proposal, preserving nested JSON objects for validation. */
    public function generate(string $brief): array
    {
        $key = self::setting('ANTHROPIC_API_KEY');
        $endpoint = self::setting('ANTHROPIC_MESSAGES_URL');
        $version = self::setting('ANTHROPIC_API_VERSION');
        $envelope = json_decode(file_get_contents(__DIR__ . '/claude-response.schema.json'), true, 512, JSON_THROW_ON_ERROR);
        // Anthropic cannot resolve local schema files. Send the recursive segment specification as context.
        $envelope['properties']['segment'] = ['type' => 'object'];
        unset($envelope['$schema']);
        $name = 'propose_campaign';
        $payload = [
            'model' => self::setting('ANTHROPIC_MODEL'),
            'max_tokens' => self::positiveInteger('ANTHROPIC_MAX_TOKENS'),
            'system' => 'Produce one campaign proposal in the language of the brief. Match its audience exactly. '
                . 'Use only the supplied segment DSL. SMS message <=160 characters, email subject <=80; '
                . 'allow space for {{first_name}} and {{last_name}} expansion. Use cart_added and purchase_completed '
                . 'for cart and purchase events. The current UTC date and time is ' . gmdate(DATE_ATOM)
                . ". Segment JSON schema:\n" . file_get_contents(__DIR__ . '/segment-query.schema.json'),
            'messages' => [['role' => 'user', 'content' => $brief]],
            'tools' => [['name' => $name, 'description' => 'Propose the audience and editable campaign copy.',
                'input_schema' => $envelope]],
            'tool_choice' => ['type' => 'tool', 'name' => $name],
        ];
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => self::positiveInteger('ANTHROPIC_TIMEOUT_SECONDS'), 'ignore_errors' => true, 'follow_location' => 0,
            'header' => ["Content-Type: application/json", "anthropic-version: $version", "x-api-key: $key"],
            'content' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]]);
        $body = @file_get_contents($endpoint, false, $context);
        $status = (int)(explode(' ', http_get_last_response_headers()[0] ?? '')[1] ?? 0);
        if ($body === false || $status !== 200) {
            throw new ClaudeException(match ($status) {
                401, 403 => 'Claude erişimi reddedildi. API anahtarını ve çalışma alanı izinlerini kontrol edin.',
                429 => 'Claude istek sınırına ulaşıldı. Bir süre sonra tekrar deneyin.',
                400, 402, 404 => 'Claude isteği kabul etmedi. Console üzerinden API bakiyesini ve model erişimini kontrol edin.',
                default => 'Claude servisine ulaşılamadı. Tekrar deneyin.',
            });
        }
        $reply = json_decode($body);
        $proposals = [];
        foreach ($reply->content ?? [] as $block) {
            if (($block->type ?? '') === 'tool_use' && ($block->name ?? '') === $name && ($block->input ?? null) instanceof stdClass) {
                $proposals[] = $block->input;
            }
        }
        if (($reply->stop_reason ?? '') !== 'tool_use' || count($proposals) !== 1) {
            throw new ClaudeException('Claude tam bir kampanya önerisi döndürmedi. Tekrar deneyin.');
        }
        return (array)$proposals[0];
    }
}
