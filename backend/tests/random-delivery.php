<?php
declare(strict_types=1);

require_once __DIR__ . '/../Delivery.php';
require_once __DIR__ . '/RandomCampaignResponses.php';
require_once __DIR__ . '/Validator.php';
require_once __DIR__ . '/SegmentReference.php';

/** Read an integer test setting from the environment and enforce its permitted range. */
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
require_once __DIR__ . '/segment-postgres.php';
$compiler = new SelectQuery($db);
checkPostgresSegments($db, $compiler);
$fixture = new RandomSegment($db);
$responses = new RandomCampaignResponses($fixture);
$reference = new SegmentReference($db, $fixture);

$total = setting('CASES', 1000, 1);
$seed = setting('SEED', random_int(0, 2147483647), 0);
mt_srand($seed);
$delivery = new Delivery($db);
$provider = new MockProvider($db);
$labels = ['id', 'first_name', 'last_name', 'phone', 'email', 'sms_consent', 'email_consent'];
$fixtureCampaigns = (int)$db->query('SELECT count(*) FROM campaigns')->fetchColumn();

/** Classify a validation exception for comparison with the expected test outcome. */
function validationOutcome(Throwable $error): string
{
    if ($error instanceof InvalidArgumentException && str_starts_with($error->getMessage(), 'Segment schema: ')) {
        return 'schema rejection';
    }
    return get_class($error) . ': ' . $error->getMessage();
}

/** Record an expected and actual result and fail the case if they differ. */
function compareResult(array &$record, string $name, mixed $expected, mixed $actual): void
{
    $record['checks'][$name] = ['expected' => $expected, 'actual' => $actual];
    if ($expected !== $actual) {
        throw new RuntimeException("$name: expected " . json_encode($expected) . ', actual ' . json_encode($actual));
    }
}

for ($i = 1; $i <= $total; $i++) {
    $validSegment = coin();
    $response = $responses->generate('Prepare a campaign for the test audience.', $validSegment);
    $query = $response['segment'];
    $json = is_string($query) ? $query : json_encode($query, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $expectedValidation = 'accepted';
    if (!$validSegment) {
        $expectedValidation = json_validate($json, 64) ? 'schema rejection' : 'JsonException: Syntax error';
    }
    $actualValidation = 'accepted';
    $record = ['JSON Query' => $query, 'subject' => $response['subject'], 'message' => $response['message'],
        'SQL' => null, 'params' => null,
        'checks' => []];
    try {
        try {
            [$record['SQL'], $record['params']] = $compiler->compileSelect($json);
        } catch (InvalidArgumentException | JsonException $error) {
            $actualValidation = validationOutcome($error);
            $record['validation error'] = $error->getMessage();
        }
        compareResult($record, 'segment validation', $expectedValidation, $actualValidation);
        $jobs = [];
        if ($actualValidation === 'accepted') {
            $expectedRows = $reference->evaluate($query);
            $stmt = $db->prepare($record['SQL']);
            $stmt->execute($record['params']);
            $columns = [];
            for ($n = 0; $n < $stmt->columnCount(); $n++) {
                $columns[] = $stmt->getColumnMeta($n)['name'];
            }
            compareResult($record, 'output columns', $labels, $columns);
            $actualRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!isset($query['order'])) {
                sort($expectedRows);
                sort($actualRows);
            }
            // Keep successful case files compact; retain the rows themselves on a mismatch.
            compareResult($record, 'segment rows', $expectedRows, $actualRows);
            $record['checks']['segment rows'] = ['expected' => count($expectedRows), 'actual' => count($actualRows)];
            $jobs = MessageValidator::expectedDeliveries($expectedRows, $response);
        }

        $expectedEnqueue = $expectedValidation === 'accepted'
            ? MessageValidator::expectedOutcome($jobs)
            : $expectedValidation;
        $result = null;
        $actualEnqueue = 'accepted';
        try {
            $result = $delivery->enqueue($response['subject'], $response['message'], $json);
        } catch (InvalidArgumentException | JsonException $error) {
            $actualEnqueue = validationOutcome($error);
        } catch (PDOException $error) {
            $actualEnqueue = (string)$error->getCode();
        }
        compareResult($record, 'enqueue and channel length limits', $expectedEnqueue, $actualEnqueue);
        compareResult($record, 'campaigns created', $result === null ? 0 : 1,
            (int)$db->query('SELECT count(*) FROM campaigns')->fetchColumn() - $fixtureCampaigns);
        compareResult($record, 'receipts before worker', 0, (int)$db->query('SELECT count(*) FROM delivery.mock_inbox')->fetchColumn());
        if ($result === null) {
            compareResult($record, 'jobs after rejection', 0, (int)$db->query('SELECT count(*) FROM delivery.jobs')->fetchColumn());
            continue;
        }
        compareResult($record, 'unique consented jobs', count($jobs), $result['queued']);
        $campaign = $db->prepare('SELECT count(*) FROM campaigns WHERE id = ? AND brief = ? AND segment_rule = CAST(? AS jsonb)');
        $campaign->execute([$result['campaign_id'], $response['message'], $json]);
        compareResult($record, 'stored campaign', 1, $campaign->fetchColumn());

        // Change one eligible recipient after enqueue in selected cases, then restore the fixture.
        $revoked = null;
        if ($jobs && $i % 5 === 0) {
            $key = array_key_first($jobs);
            [$userId, $channel] = explode('/', $key);
            $field = $channel === 'sms' ? 'sms_consent' : 'email';
            $temporary = $field === 'sms_consent' ? 'false' : 'NULL';
            $db->prepare("UPDATE users SET $field = $temporary WHERE id = ?")->execute([$userId]);
            $revoked = [$field, $field === 'sms_consent' ? 'true' : $jobs[$key]['recipient'], $userId];
            unset($jobs[$key]);
        }
        $retry = $jobs && $i % 11 === 0;
        $attempts = 0;
        $rateViolations = 0;
        $rate = $db->prepare("SELECT clock_timestamp() < c.last_attempt + interval '10 milliseconds'
            FROM delivery.jobs j JOIN delivery.channel_clock c ON c.channel = j.channel WHERE j.id = ?");
        /** Track rate-limit violations and inject a transient failure on the selected retry case. */
        $send = function (array $job) use ($provider, $retry, $i, $rate, &$rateViolations, &$attempts): int {
            $rate->execute([$job['id']]);
            $rateViolations += (int)$rate->fetchColumn();
            $attempts++;
            if ($retry && $attempts === 1) {
                return $provider($job, $i % 2 === 0 ? 1 : 3); // 429 or 503
            }
            return $provider($job, 100);
        };
        $deadline = microtime(true) + 15;
        $finished = 0;
        while ($finished < $result['queued'] + (int)$retry) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Worker timed out.');
            }
            $progress = 0;
            foreach (['sms', 'email'] as $channel) {
                $progress += (int)$delivery->processOne($channel, $send);
            }
            $finished += $progress;
            if (!$progress) {
                usleep(10000);
            }
        }
        $receipts = [];
        $stmt = $db->query('SELECT j.user_id, j.channel, i.recipient, i.subject, i.message
            FROM delivery.mock_inbox i JOIN delivery.jobs j ON j.id = i.job_id');
        foreach ($stmt as $r) {
            $receipts[$r['user_id'] . '/' . $r['channel']] = [
                'recipient' => $r['recipient'], 'subject' => $r['subject'], 'message' => $r['message'],
            ];
        }
        ksort($receipts);
        compareResult($record, 'personalized deliveries by user and channel', $jobs, $receipts);
        compareResult($record, 'attempts before channel rate limit elapsed', 0, $rateViolations);
        compareResult($record, 'provider attempts including retries', count($jobs) + (int)$retry, $attempts);
        compareResult($record, 'skipped after consent or address change', (int)($revoked !== null),
            (int)$db->query("SELECT count(*) FROM delivery.jobs WHERE status = 'skipped'")->fetchColumn());
        compareResult($record, 'sent exactly once', count($jobs), (int)$db->query('SELECT count(*) FROM delivery.mock_inbox')->fetchColumn());
        compareResult($record, 'sent jobs', count($jobs), (int)$db->query("SELECT count(*) FROM delivery.jobs WHERE status = 'sent'")->fetchColumn());
        if ($revoked) {
            [$field, $original, $userId] = $revoked;
            $db->prepare("UPDATE users SET $field = ? WHERE id = ?")->execute([$original, $userId]);
        }
        // Restore the isolated database so subsequent segments see the reference fixture.
        $db->exec('DELETE FROM delivery.mock_inbox');
        $db->exec('DELETE FROM delivery.jobs');
        $db->prepare('DELETE FROM campaigns WHERE id = ?')->execute([$result['campaign_id']]);
    } catch (Throwable $error) {
        printf("Rastgele gönderimler: %d/%d\n", $i - 1, $total);
        $record['failure'] = $error->getMessage();
        throw new RuntimeException("Case $i: $json\nReproduce: make test-query CASES=$i SEED=$seed", 0, $error);
    } finally {
        $encoded = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $separator = $i === 1 ? "\n" : ",\n";
        $entry = $separator . '    "' . $i . '": ' . str_replace("\n", "\n    ", $encoded) . "\n}\n";
        if (fseek($output, -3, SEEK_END) !== 0 || fwrite($output, $entry) !== strlen($entry)) {
            throw new RuntimeException("Could not write case $i to the JSON file.");
        }
    }
}
fclose($output);
fclose($lock);
echo "Rastgele gönderimler: $total/$total\n";
