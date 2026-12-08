<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/ResponseSchema.php';

// Read the entire candidate batch before replacing the file used for manual review.
$records = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
if (!$records instanceof stdClass || !(array)$records) {
    throw new UnexpectedValueException('Expected a nonempty object of indexed Claude proposals.');
}
foreach ($records as $id => $entry) {
    if (!$entry instanceof stdClass || !is_string($entry->brief ?? null) || !property_exists($entry, 'Claude output')) {
        throw new UnexpectedValueException("Incomplete proposal record at index $id.");
    }
    $proposal = $entry->{'Claude output'};
    $passed = false;
    if ($proposal instanceof stdClass) {
        try {
            validateCampaignResponse($proposal);
            $passed = true;
        } catch (InvalidArgumentException $error) {
            // A schema violation rejects this proposal and leaves the remaining ones available for review.
        }
    }
    $records->{$id} = ['brief' => $entry->brief, 'Claude output' => $proposal, 'passed' => $passed];
}

// Publish atomically so an interrupted validation run cannot leave a partial report.
$destination = __DIR__ . '/output/claude-results.json';
$json = json_encode($records, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . PHP_EOL;
$temp = tempnam(dirname($destination), '.claude-results-');
if ($temp === false) throw new RuntimeException('Could not create a temporary results file.');
try {
    if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $destination)) {
        throw new RuntimeException('Could not write the schema review results.');
    }
} finally {
    if (is_file($temp)) unlink($temp);
}
