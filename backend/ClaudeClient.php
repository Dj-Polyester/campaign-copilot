<?php
declare(strict_types=1);
require_once __DIR__ . '/ProposalStream.php';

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
    public function generate(string $brief, ?callable $onContent = null, ?callable $onSegment = null, ?array &$failedOutput = null, ?string $feedback = null): array
    {
        $failedOutput = null;
        $key = self::setting('ANTHROPIC_API_KEY');
        $endpoint = self::setting('ANTHROPIC_MESSAGES_URL');
        $version = self::setting('ANTHROPIC_API_VERSION');
        $envelope = json_decode(file_get_contents(__DIR__ . '/claude-response.schema.json'), flags: JSON_THROW_ON_ERROR);
        // Bundle the local segment reference so the tool can resolve its recursive definitions in one document.
        $segmentFile = $envelope->properties->segment->{'$ref'};
        $segment = json_decode(file_get_contents(__DIR__ . '/' . $segmentFile), flags: JSON_THROW_ON_ERROR);
        $envelope->{'$defs'} = $segment->{'$defs'};
        unset($segment->{'$defs'}, $segment->{'$schema'});
        $envelope->properties->segment = $segment;
        $name = 'propose_campaign';
        $payload = [
            'model' => self::setting('ANTHROPIC_MODEL'),
            'max_tokens' => self::positiveInteger('ANTHROPIC_MAX_TOKENS'),
            'system' => 'Produce one campaign proposal in the language of the brief. Match its audience exactly. '
                . 'Use the audience rules in the tool schema and '
                . 'allow space for {{first_name}} and {{last_name}} expansion. Use cart_added and purchase_completed '
                . 'for cart and purchase events. The current UTC date and time is ' . gmdate(DATE_ATOM),
            'messages' => [['role' => 'user', 'content' => $brief]],
            'tools' => [['name' => $name, 'description' => 'Propose the audience and editable campaign copy.',
                'input_schema' => $envelope]],
            'tool_choice' => ['type' => 'tool', 'name' => $name],
        ];
        if ($feedback !== null) {
            // Keep the original brief intact alongside the exact correction recorded by the backend.
            $payload['messages'][0]['content'] = [
                ['type' => 'text', 'text' => $brief],
                ['type' => 'text', 'text' => $feedback],
            ];
        }
        if ($onContent !== null) {
            $payload['system'] .= ' Write the segment field first, then subject, then message.';
            $payload['stream'] = true;
            $payload['tools'][0]['eager_input_streaming'] = true;
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'timeout' => self::positiveInteger('ANTHROPIC_TIMEOUT_SECONDS'), 'ignore_errors' => true, 'follow_location' => 0,
            'header' => ["Content-Type: application/json", "anthropic-version: $version", "x-api-key: $key"],
            'content' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]]);
        $handle = @fopen($endpoint, 'rb', false, $context);
        $status = (int)(explode(' ', http_get_last_response_headers()[0] ?? '')[1] ?? 0);
        if ($handle === false || $status !== 200) {
            if (is_resource($handle)) fclose($handle);
            throw new ClaudeException(match ($status) {
                401, 403 => 'Claude erişimi reddedildi. API anahtarını ve çalışma alanı izinlerini kontrol edin.',
                429 => 'Claude istek sınırına ulaşıldı. Bir süre sonra tekrar deneyin.',
                400, 402, 404 => 'Claude isteği kabul etmedi. Console üzerinden API bakiyesini ve model erişimini kontrol edin.',
                default => 'Claude servisine ulaşılamadı. Tekrar deneyin.',
            });
        }
        try {
            if ($onContent !== null) {
                $input = new ProposalStream();
                try {
                    return $this->readProposal($handle, $name, $input, $onContent, $onSegment);
                } catch (Throwable $e) {
                    // A preview callback can reject the segment before the remaining fields arrive.
                    if ($input->json !== '') $failedOutput = ['partial' => $input->json];
                    throw $e;
                }
            }
            $raw = stream_get_contents($handle);
            $reply = json_decode($raw);
        } finally {
            fclose($handle);
        }
        $proposals = [];
        foreach ($reply->content ?? [] as $block) {
            if (($block->type ?? '') === 'tool_use' && ($block->name ?? '') === $name && ($block->input ?? null) instanceof stdClass) {
                $proposals[] = $block->input;
            }
        }
        if (($reply->stop_reason ?? '') !== 'tool_use' || count($proposals) !== 1) {
            $failedOutput = ['incomplete' => $reply->content ?? $raw];
            throw new ClaudeException('Claude tam bir kampanya önerisi döndürmedi. Tekrar deneyin.');
        }
        return (array)$proposals[0];
    }

    /** Consume Anthropic SSE frames and accept only a complete call to the requested tool. */
    private function readProposal($handle, string $name, ProposalStream $input, callable $onContent, ?callable $onSegment): array
    {
        $index = null;
        $closed = false;
        $reason = null;
        while (($line = fgets($handle)) !== false) {
            if (!str_starts_with($line, 'data:')) continue;
            $event = json_decode(substr($line, 5), flags: JSON_THROW_ON_ERROR);
            switch ($event->type ?? '') {
                case 'content_block_start':
                    if (($event->content_block->type ?? '') !== 'tool_use') break;
                    if ($index !== null || $event->content_block->name !== $name) {
                        throw new ClaudeException('Claude beklenmeyen bir araç çağrısı döndürdü.');
                    }
                    $index = $event->index;
                    break;
                case 'content_block_delta':
                    if ($index !== null && !$closed && $event->index === $index && $event->delta->type === 'input_json_delta') {
                        $input->append($event->delta->partial_json, $onContent, $onSegment);
                    }
                    break;
                case 'content_block_stop':
                    if ($event->index === $index) $closed = true;
                    break;
                case 'message_delta':
                    $reason = $event->delta->stop_reason ?? $reason;
                    break;
                case 'message_stop':
                    if ($closed && $reason === 'tool_use') {
                        $proposal = json_decode($input->json, flags: JSON_THROW_ON_ERROR);
                        if ($proposal instanceof stdClass) return (array)$proposal;
                    }
                    break 2;
                case 'error':
                    break 2;
            }
        }
        throw new ClaudeException('Claude akışı tamamlanamadı. Tekrar deneyin.');
    }
}
