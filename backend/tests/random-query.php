<?php
declare(strict_types=1);

require_once __DIR__ . '/../SelectQuery.php';
require_once __DIR__ . '/RandomSegment.php';
require_once __DIR__ . '/SegmentReference.php';

function setting(string $key, int $fallback, int $min): int
{
    $raw = getenv($key);
    if ($raw === false || $raw === '') {
        return $fallback;
    }
    $number = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => 2147483647]]);
    if ($number === false) {
        throw new InvalidArgumentException("Invalid $key: $raw");
    }
    return $number;
}

function pick(array $items): mixed
{
    return $items[mt_rand(0, count($items) - 1)];
}

const MAX_DEPTH = 2;

function coin(): bool
{
    return mt_rand() / mt_getrandmax() > 0.5;
}

function branch(int $depth): bool
{
    // Short-circuit at the depth limit before drawing another random number.
    return $depth < MAX_DEPTH && coin();
}

$outputDir = __DIR__ . '/output';
if (!is_dir($outputDir) && !mkdir($outputDir) && !is_dir($outputDir)) {
    throw new RuntimeException("Could not create output directory: $outputDir");
}
$outputPath = $outputDir . '/random-queries.json';
// Hold the directory lock while replacing and writing the JSON file so concurrent runs cannot interleave.
$lock = fopen($outputDir, 'r');
if ($lock === false || !flock($lock, LOCK_EX)) {
    throw new RuntimeException("Could not lock output directory: $outputDir");
}
if ((file_exists($outputPath) || is_link($outputPath)) && !unlink($outputPath)) {
    throw new RuntimeException("Could not delete previous JSON file: $outputPath");
}
$output = fopen($outputPath, 'xb');
if ($output === false) {
    throw new RuntimeException("Could not create JSON file: $outputPath");
}

if (fwrite($output, "{\n}\n") !== 4) {
    throw new RuntimeException("Could not initialize JSON object: $outputPath");
}

$db = new PDO(getenv('PG_DSN'), getenv('PGUSER'), getenv('PGPASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
// Small fixtures do not benefit from PostgreSQL JIT compilation.
$db->exec('SET jit = off');
$compiler = new SelectQuery($db);
$fixture = new RandomSegment($db);
$reference = new SegmentReference($db, $fixture);

$total = setting('CASES', 1000, 1);
$seed = setting('SEED', random_int(0, 2147483647), 0);
mt_srand($seed);
echo "Random queries: CASES=$total SEED=$seed\n";
for ($i = 1; $i <= $total; $i++) {
    // Write each case before execution so a failing query can be inspected and replayed.
    $query = $fixture->generate();
    $json = json_encode($query, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    $sql = null;
    $parameters = null;
    try {
        try {
            [$sql, $parameters] = $compiler->compileSelect($json);
        } finally {
            // Insert before the closing brace so the file remains readable if this case fails.
            $record = json_encode(['JSON Query' => $query, 'SQL' => $sql, 'params' => $parameters],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
            $separator = $i === 1 ? "\n" : ",\n";
            $entry = $separator . '    "' . $i . '": ' . str_replace("\n", "\n    ", $record) . "\n}\n";
            if (fseek($output, -3, SEEK_END) !== 0 || fwrite($output, $entry) !== strlen($entry)) {
                throw new RuntimeException("Could not write case $i to the JSON file.");
            }
        }
        $expected = $reference->evaluate($query);
        $stmt = $db->prepare($sql);
        $stmt->execute($parameters);
        // Result metadata is available even when the segment matches no users.
        $expectedLabels = ['id', 'first_name', 'last_name', 'phone', 'email', 'sms_consent', 'email_consent'];
        $actualLabels = [];
        for ($index = 0; $index < $stmt->columnCount(); $index++) {
            $actualLabels[] = $stmt->getColumnMeta($index)['name'];
        }
        if ($actualLabels !== $expectedLabels) {
            throw new RuntimeException('Expected columns: ' . json_encode($expectedLabels)
                . "\nActual columns: " . json_encode($actualLabels));
        }
        $actual = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // Without ORDER BY, compare row contents and multiplicities regardless of their order.
        if (!isset($query['order'])) {
            sort($actual);
            sort($expected);
        }
        if ($expected !== $actual) {
            throw new RuntimeException('Expected: ' . json_encode($expected) . "\nActual: " . json_encode($actual));
        }
    } catch (Throwable $error) {
        throw new RuntimeException("Case $i: $json\nReproduce: make test-query CASES=$i SEED=$seed", 0, $error);
    }
}
fclose($output);
fclose($lock);
echo "Random cases passed: $total.\n";
