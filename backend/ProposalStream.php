<?php
declare(strict_types=1);

/** Extract incremental top-level copy fields while retaining the original JSON for final validation. */
final class ProposalStream
{
    public string $json = '';
    private int $offset = 0;
    private int $depth = 0;
    private ?int $segmentStart = null;
    private ?string $role = null;
    private string $key = '';
    private bool $afterColon = false;

    /** Forward complete characters from this fragment, retaining unfinished JSON escapes until the next one. */
    public function append(string $fragment, callable $emit, ?callable $onSegment = null): void
    {
        $this->json .= $fragment;
        $delta = [];
        $end = strlen($this->json);
        while ($this->offset < $end) {
            $ch = $this->json[$this->offset];
            if ($this->role === null) {
                if ($ch === '{' && $this->depth === 1 && $this->afterColon && $this->key === 'segment') {
                    $this->segmentStart = $this->offset;
                }
                if ($ch === '}' && $this->depth === 2 && $this->segmentStart !== null) {
                    if ($onSegment !== null) {
                        $segment = substr($this->json, $this->segmentStart, $this->offset - $this->segmentStart + 1);
                        $onSegment(json_decode($segment, flags: JSON_THROW_ON_ERROR));
                    }
                    $this->segmentStart = null;
                }
                if ($ch === '{' || $ch === '[') ++$this->depth;
                if ($ch === '}' || $ch === ']') --$this->depth;
                if ($ch === ':') $this->afterColon = true;
                if ($ch === ',') $this->afterColon = false;
                if ($ch === '"') {
                    $this->role = 'skip';
                    if ($this->depth === 1 && !$this->afterColon) {
                        $this->key = '';
                        $this->role = 'key';
                    } elseif ($this->depth === 1 && in_array($this->key, ['subject','message'], true)) {
                        $this->role = $this->key;
                    }
                }
                ++$this->offset;
                continue;
            }
            if ($ch === '"') {
                $this->role = null;
                ++$this->offset;
                continue;
            }
            if ($ch === '\\') {
                if ($this->offset + 1 >= $end) break;
                $length = $this->json[$this->offset + 1] === 'u' ? 6 : 2;
                // A UTF-16 high surrogate must be decoded with its following low surrogate.
                if ($length === 6 && preg_match('/^d[89ab]/i', substr($this->json, $this->offset + 2, 2))) {
                    $length = 12;
                }
                if ($this->offset + $length > $end) break;
                $text = json_decode('"' . substr($this->json, $this->offset, $length) . '"', flags: JSON_THROW_ON_ERROR);
            } else {
                $length = strcspn($this->json, '"\\', $this->offset);
                $text = substr($this->json, $this->offset, $length);
            }
            $this->offset += $length;
            if ($this->role === 'key') $this->key .= $text;
            elseif ($this->role !== 'skip') $delta[$this->role] = ($delta[$this->role] ?? '') . $text;
        }
        foreach ($delta as $field => $text) $emit($field, $text);
    }
}
