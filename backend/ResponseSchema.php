<?php
declare(strict_types=1);
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;

require_once __DIR__ . '/vendor/autoload.php';

/**
 * Validate the complete model response and its nested segment against the local JSON schemas.
 * @throws InvalidArgumentException If the response violates the campaign contract.
 */
function validateCampaignResponse(stdClass $input): void
{
    $validator = new CompliantValidator();
    foreach (['claude-response', 'segment-query'] as $name) {
        $path = __DIR__ . "/$name.schema.json";
        $validator->resolver()->registerFile('file://' . $path, $path);
    }
    $result = $validator->validate($input, 'file://' . __DIR__ . '/claude-response.schema.json');
    if ($result->hasError()) {
        throw new InvalidArgumentException('Campaign response: ' . json_encode((new ErrorFormatter())->format($result->error()), JSON_UNESCAPED_UNICODE));
    }
}
