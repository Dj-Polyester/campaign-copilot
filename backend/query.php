<?php
declare(strict_types=1);

require_once __DIR__ . '/SelectQuery.php';

/** Print a JSON result followed by a newline for command-line consumers. */
function outputJson(mixed $value): void
{
    echo json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), PHP_EOL;
}

try {
    $mode = $argv[1] ?? '';
    if (!in_array($mode, ['compile', 'run'], true)) {
        throw new RuntimeException('Usage: php backend/query.php compile|run (input: stdin)');
    }
    $dsn = getenv('PG_DSN') ?: throw new RuntimeException('PG_DSN must be set.');
    $db = new PDO($dsn, getenv('PGUSER') ?: null, getenv('PGPASSWORD') ?: null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $query = new SelectQuery($db);
    $input = stream_get_contents(STDIN);
    [$sql, $params] = $query->compileSelect($input);
    if ($mode === 'compile') {
        outputJson(['sql' => $sql, 'params' => $params]);
        exit;
    }
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    outputJson($stmt->fetchAll(PDO::FETCH_ASSOC));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}

