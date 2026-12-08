<?php
declare(strict_types=1);

// Summarize the reviewed model outputs without a database, model key or network request.
$records = json_decode(file_get_contents(__DIR__ . '/output/claude-results.json'), false, 512, JSON_THROW_ON_ERROR);
if (!$records instanceof stdClass || !(array)$records) {
    throw new RuntimeException('Expected a nonempty object of indexed Claude results.');
}
$failed = [];
foreach ($records as $id => $entry) {
    if (!is_string($entry->brief ?? null) || !property_exists($entry, 'Claude output')
        || !is_bool($entry->passed ?? null)) {
        throw new RuntimeException("Malformed result at index $id.");
    }
    if (!$entry->passed) $failed[] = $id;
}
$total = count((array)$records);
printf("Claude brief: %d/%d geçti", $total - count($failed), $total);
if ($failed) printf("; başarısız brief indeksleri: %s", implode(', ', $failed));
echo "\n";
exit($failed ? 1 : 0);
