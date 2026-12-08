<?php
declare(strict_types=1);

require_once __DIR__ . '/Delivery.php';
require_once __DIR__ . '/ClaudeClient.php';
require_once __DIR__ . '/ResponseSchema.php';

/** Write the JSON API payload with the requested HTTP status. */
function respond(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** Log the diagnostic and return a reference that is safe to display to the user. */
function publicProblem(string $diagnostic): array
{
    $code = 'ERR-' . strtoupper(bin2hex(random_bytes(6)));
    error_log("[$code] $diagnostic");
    return ['code' => $code, 'error' => "Bir hata meydana geldi. Hata kodu: $code"];
}

/** Flush one named server-sent event with its JSON payload. */
function streamEvent(string $event, array $data): void
{
    echo "event: $event\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n\n";
    flush();
}

/** Build a unique recipient set with the same channel eligibility for counts and preview pages. */
function audienceMembers(PDO $db, stdClass $segment): array
{
    [$sql, $params] = (new SelectQuery($db))->compileSelect(json_encode($segment, JSON_THROW_ON_ERROR));
    return ["WITH members AS (SELECT DISTINCT s.*, (sms_consent AND phone <> '') AS sms_ok,
        (email_consent AND email <> '') AS email_ok FROM ($sql) s)", $params];
}

/** Count distinct segment members, eligible recipients per channel, and people reachable on either channel. */
function audience(PDO $db, stdClass $segment): array
{
    [$members, $params] = audienceMembers($db, $segment);
    $stmt = $db->prepare("$members SELECT count(*) AS matched, count(*) FILTER (WHERE sms_ok) AS sms,
        count(*) FILTER (WHERE email_ok) AS email, count(*) FILTER (WHERE sms_ok OR email_ok) AS reachable FROM members");
    $stmt->execute($params);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/** Group job and attempt totals by channel and status, optionally restricting them to one campaign. */
function counts(PDO $db, ?int $campaign): array
{
    $where = $campaign === null ? '' : 'WHERE campaign_id = ?';
    $stmt = $db->prepare("SELECT channel, status, count(*) AS total, sum(attempts) AS attempts
        FROM delivery.jobs $where GROUP BY channel, status ORDER BY channel, status");
    $stmt->execute($campaign === null ? [] : [$campaign]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Return one ordered page and use an extra row to detect whether another page exists. */
function recordPage(PDO $db, string $sql, array $params = []): array
{
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 2147483647],
    ]);
    if ($page === false) {
        throw new InvalidArgumentException('Geçersiz sayfa numarası.');
    }
    $stmt = $db->prepare($sql . ' LIMIT 26 OFFSET ?');
    $stmt->execute([...$params, ($page - 1) * 25]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return ['rows' => array_slice($rows, 0, 25), 'hasMore' => count($rows) > 25];
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];
if (!str_starts_with($path, '/api/')) {
    if ($method === 'GET' && in_array($path, ['/', '/index.html', '/app.js', '/style.css', '/licenses.txt'], true)) {
        if ($path === '/') {
            header('Content-Type: text/html; charset=utf-8');
            readfile($_SERVER['DOCUMENT_ROOT'] . '/index.html');
            return;
        }
        return false;
    }
    respond(publicProblem('Sayfa bulunamadı.'), 404);
    return;
}
header('Cache-Control: no-store');
$stream = false;
try {
    $db = new PDO(getenv('PG_DSN'), getenv('PGUSER'), getenv('PGPASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($method === 'POST') {
        if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            respond(publicProblem('JSON gövdesi gerekli.'), 415);
            return;
        }
        $raw = file_get_contents('php://input', false, null, 0, 65537);
        if (strlen($raw) > 65536) {
            respond(publicProblem('İstek çok uzun.'), 413);
            return;
        }
        $input = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    }
    if ($method === 'GET' && $path === '/api/health') {
        $db->query('SELECT 1 FROM delivery.jobs LIMIT 0');
        $db->query('SELECT 1 FROM campaign_drafts LIMIT 0');
        respond(['status' => 'ok', 'model' => isset($campaignModel) ? get_class($campaignModel) : 'Claude', 'provider' => 'mock']);
    } elseif ($method === 'GET' && $path === '/api/metrics') {
        respond(['channels' => counts($db, null)]);
    } elseif ($method === 'GET' && preg_match('~^/api/drafts/([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})/recipients$~D', $path, $m)) {
        $stmt = $db->prepare("SELECT proposal->'segment' FROM campaign_drafts WHERE id = ?");
        $stmt->execute([$m[1]]);
        $segment = $stmt->fetchColumn();
        if ($segment === false) {
            respond(publicProblem('Taslak bulunamadı.'), 404);
            return;
        }
        [$members, $params] = audienceMembers($db, json_decode($segment, flags: JSON_THROW_ON_ERROR));
        respond(recordPage($db, "$members SELECT id, first_name, last_name, phone, email, sms_consent, email_consent
            FROM members WHERE sms_ok OR email_ok ORDER BY id", $params));
    } elseif ($method === 'GET' && preg_match('~^/api/tables/(users|products|user_events|campaigns)$~D', $path, $m)) {
        respond(recordPage($db, "SELECT * FROM public.{$m[1]} ORDER BY id"));
    } elseif ($method === 'GET' && preg_match('~^/api/campaigns/([0-9]+)/jobs$~D', $path, $m)) {
        respond(recordPage($db, "SELECT j.id, j.user_id, j.campaign_id, j.channel, j.subject,
                j.message, j.attempts, j.available_at, u.first_name, u.last_name, u.email,
                u.phone, u.city, u.sms_consent, u.email_consent, u.created_at
            FROM delivery.jobs j JOIN public.users u ON u.id = j.user_id
            WHERE j.campaign_id = ? AND j.status = 'sent' ORDER BY j.id", [$m[1]]));
    } elseif ($method === 'GET' && $path === '/api/campaigns') {
        respond(['campaigns' => $db->query('SELECT campaign_id AS id, brief, created_at FROM campaign_drafts
            WHERE campaign_id IS NOT NULL ORDER BY campaign_id DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC)]);
    } elseif ($method === 'POST' && $path === '/api/drafts') {
        $brief = $input['brief'] ?? null;
        if (!is_string($brief) || trim($brief) === '' || strlen($brief) > 4000) {
            throw new InvalidArgumentException('1–4000 bayt arasında bir brief girin.');
        }
        $jsonClient = ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
        // Set event-stream headers lazily so errors before the first preview still have an HTTP status.
        $emit = static function (string $event, array $data) use (&$stream): void {
            if (!$stream) {
                header('Content-Type: text/event-stream; charset=utf-8');
                header('X-Accel-Buffering: no');
                $stream = true;
            }
            streamEvent($event, $data);
        };
        $previewSegment = null;
        $size = null;
        $onSegment = static function (stdClass $segment) use ($db, $emit, &$previewSegment, &$size): void {
            $size = audience($db, $segment);
            $previewSegment = $segment;
            $emit('audience', ['audience' => $size, 'segment' => $segment]);
        };
        $onContent = static fn(string $field, string $text) => $emit('content', ['field' => $field, 'text' => $text]);
        $model = $campaignModel ?? new ClaudeClient();
        $configuredLimit = getenv('CLAUDE_DRAFT_MAX_ATTEMPTS');
        $maxAttempts = filter_var($configuredLimit === false ? 3 : $configuredLimit,
            FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($maxAttempts === false) throw new RuntimeException('CLAUDE_DRAFT_MAX_ATTEMPTS must be a positive integer.');
        $feedback = null;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $proposal = $response = $failedOutput = $previewSegment = $size = null;
            try {
                $proposal = $model->generate($brief, $jsonClient ? null : $onContent,
                    $jsonClient ? null : $onSegment, $failedOutput, $feedback);
                $json = json_encode($proposal, JSON_THROW_ON_ERROR);
                $response = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                validateCampaignResponse($response);
                if ($previewSegment != $response->segment) {
                    $size = audience($db, $response->segment);
                    if (!$jsonClient) $emit('audience', ['audience' => $size, 'segment' => $response->segment]);
                }
                break;
            } catch (InvalidArgumentException | JsonException | PDOException $e) {
                // Only model output and query errors can be corrected by another generation.
                $rejected = $proposal ?? $failedOutput;
                $sqlClass = substr((string)$e->getCode(), 0, 2);
                if ($rejected === null || $attempt === $maxAttempts ||
                    ($e instanceof PDOException && !in_array($sqlClass, ['21','22','42'], true))) throw $e;
                $feedback = "Return a complete corrected proposal for the original brief. Backend validation rejected this output: "
                    . json_encode(['error' => $e->getMessage(), 'output' => $rejected],
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                $next = $attempt + 1;
                error_log("[Claude feedback $next/$maxAttempts] $feedback");
                if (!$jsonClient) $emit('retry', ['attempt' => $next, 'maxAttempts' => $maxAttempts]);
            }
        }
        $stmt = $db->prepare('INSERT INTO campaign_drafts(id, brief, proposal) VALUES (gen_random_uuid(), ?, CAST(? AS jsonb)) RETURNING id');
        $stmt->execute([$brief, $json]);
        $id = $stmt->fetchColumn();
        // JSON clients receive the complete validated proposal; the studio consumes SSE.
        if ($jsonClient) {
            respond(['draft' => $id, 'proposal' => $response, 'audience' => $size]);
            return;
        }
        $emit('ready', ['draft' => $id, 'subject' => $proposal['subject'], 'message' => $proposal['message']]);
    } elseif ($method === 'POST' && preg_match('~^/api/drafts/([0-9a-f-]{36})/approve$~D', $path, $m)) {
        foreach (['subject','sms','email'] as $field) {
            if (!is_string($input[$field] ?? null) || trim($input[$field]) === '') {
                throw new InvalidArgumentException('Konu, SMS ve e-posta metinlerini doldurun.');
            }
        }
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT * FROM campaign_drafts WHERE id = ? FOR UPDATE');
        $stmt->execute([$m[1]]);
        $draft = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$draft) {
            $db->rollBack();
            respond(publicProblem('Taslak bulunamadı.'), 404);
            return;
        }
        $id = $draft['campaign_id'];
        if ($id === null) {
            $proposal = json_decode($draft['proposal'], false, 512, JSON_THROW_ON_ERROR);
            $result = (new Delivery($db))->enqueue($input['subject'], $input['sms'], json_encode($proposal->segment, JSON_THROW_ON_ERROR), $input['email'], $draft['brief']);
            $id = $result['campaign_id'];
            $db->prepare('UPDATE campaign_drafts SET campaign_id = ? WHERE id = ?')->execute([$id, $m[1]]);
        }
        $db->commit();
        respond(['campaign' => (int)$id]);
    } elseif ($method === 'GET' && preg_match('~^/api/campaigns/(\d+)/events$~D', $path, $m)) {
        $id = (int)$m[1];
        $stmt = $db->prepare('SELECT brief FROM campaign_drafts WHERE campaign_id = ?');
        $stmt->execute([$id]);
        $brief = $stmt->fetchColumn();
        if ($brief === false) {
            respond(publicProblem('Kampanya bulunamadı.'), 404);
            return;
        }
        header('Content-Type: text/event-stream; charset=utf-8');
        $stream = true;
        for ($i = 0; $i < 8 && !connection_aborted(); $i++) {
            $rows = counts($db, $id);
            $done = !in_array('pending', array_column($rows, 'status'), true);
            streamEvent('progress', ['channels' => $rows, 'brief' => $brief, 'done' => $done]);
            if ($done) break;
            usleep(700000);
        }
    } else {
        respond(publicProblem('İstek bulunamadı.'), 404);
    }
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    $invalid = $e instanceof InvalidArgumentException || $e instanceof JsonException;
    if ($e instanceof PDOException && $e->getCode() === '23514') {
        $invalid = true;
    }
    $diagnostic = get_class($e) . ': ' . $e->getMessage();
    if ($path === '/api/drafts') {
        // Keep model output on the server and tie it to the same public error reference.
        $output = isset($proposal) ? ['proposal' => $proposal] : ($failedOutput ?? null);
        if ($output !== null) {
            $diagnostic .= ' | Claude output: ' . json_encode($output,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }
    $problem = publicProblem($diagnostic);
    if ($stream) streamEvent('failure', $problem);
    else {
        // Preserve the rejected model object for JSON clients evaluating draft quality.
        if ($path === '/api/drafts' && isset($response) && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
            $problem['proposal'] = $response;
        }
        respond($problem, $invalid ? 422 : 503);
    }
}
