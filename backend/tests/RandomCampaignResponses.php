<?php
declare(strict_types=1);

require_once __DIR__ . '/RandomSegment.php';

/** Choose one item using the seeded test random number generator. */
function pick(array $items): mixed
{
    return $items[mt_rand(0, count($items) - 1)];
}

const MAX_DEPTH = 2;

/** Return a random boolean for a reproducible test choice. */
function coin(): bool
{
    return mt_rand() / mt_getrandmax() > 0.5;
}

/** Decide whether to generate another branch within the test depth limit. */
function branch(int $depth): bool
{
    // Short-circuit at the depth limit before drawing another random number.
    return $depth < MAX_DEPTH && coin();
}

// Use the seeded RNG for every choice so CASES and SEED can replay a failure.
/** Generate a random string containing characters that exercise encoding and serialization. */
function randomCharacters(int $minLength = 0, int $maxLength = 20): string
{
    $text = '';
    $length = mt_rand($minLength, $maxLength);
    for ($i = 0; $i < $length; $i++) {
        $text .= pick(['a', 'Z', 'ş', '9', ' ', '"', '{', '}', '?', "\n"]);
    }
    return $text;
}

/** Generate an arbitrary JSON-compatible value within a bounded nesting depth. */
function randomJsonValue(int $depth = 0): mixed
{
    $kind = mt_rand(0, $depth < MAX_DEPTH ? 6 : 4);
    if ($kind < 5) {
        return match ($kind) {
            0 => randomCharacters(),
            1 => mt_rand(-10000, 10000),
            2 => mt_rand(-10000, 10000) + 0.5,
            3 => coin(),
            4 => null,
        };
    }
    $items = [];
    $size = mt_rand(0, 4);
    for ($i = 0; $i < $size; $i++) {
        $items[] = randomJsonValue($depth + 1);
    }
    if ($kind === 5) {
        return $items;
    }
    $object = new stdClass();
    foreach ($items as $value) {
        $object->{randomCharacters()} = $value;
    }
    return $object;
}

final class RandomCampaignResponses
{
    /** Use the supplied segment fixture to generate randomized campaign responses. */
    public function __construct(private RandomSegment $fixture) {}

    // The dummy prompt has no effect on the seeded output.
    /** Generate a test response with a valid or deliberately malformed segment and randomized copy. */
    public function generate(string $prompt, ?bool $validSegment = null): array
    {
        return [
            'segment' => $this->randomQuery($validSegment ?? coin()),
            'subject' => $this->randomText(80),
            'message' => $this->randomText(160),
        ];
    }

    /** Generate message text around a channel limit, optionally inserting personalization tokens. */
    private function randomText(int $limit): string
    {
        $text = match (mt_rand(0, 7)) {
            0 => randomCharacters($limit, $limit),
            1 => randomCharacters($limit + 1, $limit + 1),
            2 => randomCharacters(1) . ' %',
            default => randomCharacters(1),
        };
        $tokens = pick([[], ['{{first_name}}'], ['{{last_name}}'], ['{{first_name}}', '{{last_name}}']]);
        // Each token stays in one piece when choosing the next insertion point.
        $parts = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($tokens as $token) {
            array_splice($parts, mt_rand(0, count($parts)), 0, [$token]);
        }
        return implode('', $parts);
    }

    /** Generate a valid segment or introduce a randomly selected validation error. */
    private function randomQuery(bool $valid): mixed
    {
        if ($valid) {
            return $this->fixture->generate();
        }
        $kind = pick(['json', 'raw', 'field', 'missing_column', 'extra_column', 'swapped_columns', 'filter', 'order', 'limit']);
        if ($kind === 'raw') {
            return '!' . randomCharacters();
        }
        if ($kind === 'json') {
            $value = randomJsonValue();
            // A string segment is passed to the compiler as JSON source text.
            return is_string($value) ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : $value;
        }
        $value = $this->fixture->generate();
        switch ($kind) {
            case 'field':
                unset($value[pick(['select', 'from'])]);
                break;
            case 'missing_column':
                array_splice($value['select'], array_rand($value['select']), 1);
                break;
            case 'extra_column':
                $value['select'][] = 'users.city';
                break;
            case 'swapped_columns':
                [$a, $b] = array_rand($value['select'], 2);
                [$value['select'][$a], $value['select'][$b]] = [$value['select'][$b], $value['select'][$a]];
                break;
            case 'filter':
                $value['where'] = ['column' => 'users.id', 'op' => '!' . randomCharacters(), 'value' => randomJsonValue()];
                break;
            case 'order':
                $value['order'] = [['column' => 'users.id', 'direction' => randomCharacters()]];
                break;
            case 'limit':
                $value['order'] = [['column' => 'users.id', 'direction' => 'asc']];
                $value['limit'] = mt_rand(-1000, -1);
                break;
        }
        return $value;
    }
}
