<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/ResponseSchema.php';
require_once dirname(__DIR__) . '/SelectQuery.php';
require_once __DIR__ . '/Validator.php';

/** Evaluate the same schema and SQL used by the application, plus the fixture's intended audience. */
function evaluateBrief(PDO $db, stdClass $proposal, array $expected): bool
{
    validateCampaignResponse($proposal);
    [$sql, $params] = (new SelectQuery($db))->compileSelect(json_encode($proposal->segment, JSON_THROW_ON_ERROR));
    $query = $db->prepare($sql);
    $query->execute($params);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC);
    $ids = array_values(array_unique(array_column($rows, 'id')));
    sort($ids);
    $jobs = MessageValidator::expectedDeliveries($rows, (array)$proposal);
    if ($ids !== $expected) {
        fwrite(STDERR, 'Expected users ' . json_encode($expected) . ', received ' . json_encode($ids) . "\n");
        return false;
    }
    if (MessageValidator::expectedOutcome($jobs) !== 'accepted') {
        fwrite(STDERR, "Personalized SMS or email subject exceeds its channel limit.\n");
        return false;
    }
    return trim($proposal->subject) !== '' && trim($proposal->message) !== '';
}

/** Replace the JSON file atomically so an interrupted write cannot damage the saved cases. */
function saveBriefs(string $path, array $records): void
{
    $json = json_encode((object)$records, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    $temporary = tempnam(dirname($path), '.briefs-');
    try {
        if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $path)) {
            throw new RuntimeException('Could not write the Claude evaluation file.');
        }
    } finally {
        if (is_file($temporary)) unlink($temporary);
    }
}

$path = __DIR__ . '/output/claude-results.json';
// Keep each brief paired with its expected audience in the deterministic test database.
$cases = [
    1 => ["Yeni koleksiyonumuzu bütün kullanıcılarımıza tek cümleyle duyur.", [101, 102, 103, 104, 105, 106, 107, 108, 109, 110]],
    2 => ["Ankara’da yaşayanlara hafta sonu indirimini duyur. Kısa bir davet yaz.", [102, 107]],
    3 => ["İzmir veya Bursa’da oturan müşterilere yaz fırsatlarını hatırlat.", [104, 106, 109]],
    4 => ["SMS ve e-posta izinlerinin ikisini de vermiş kişilere teşekkür et.", [101, 105, 109]],
    5 => ["Geçmişte en az bir satın alma tamamlamış kişileri yeni kampanyamıza davet et.", [104, 105, 107]],
    6 => ["Sepete ürün ekleme olayı olan ve hiç satın alma olayı olmayan kullanıcılara kısa bir hatırlatma yaz.", [101, 106]],
    7 => ["Ürün adı tam olarak Kalem olan ürünü görüntülemiş kişilere okul fırsatlarını duyur.", [101, 102]],
    8 => ["Hiçbir etkinlik kaydı bulunmayan İstanbul sakinlerine hoş geldin mesajı gönder.", [103, 110]],
];
$db = new PDO(getenv('PG_DSN'), getenv('PGUSER'), getenv('PGPASSWORD'));
$db->exec("SET default_transaction_read_only = on");
$db->exec("SET statement_timeout = '5s'");
$results = [];
foreach ($cases as $id => [$brief, $expectedIds]) {
    // Call the production HTTP route and capture its actual proposal, even on validation failure.
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: application/json\r\nAccept: application/json",
        'content' => json_encode(['brief' => $brief], JSON_THROW_ON_ERROR),
        'timeout' => 120, 'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $body = file_get_contents($argv[1] . '/api/drafts', false, $context);
    $reply = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
    $status = (int)(explode(' ', http_get_last_response_headers()[0] ?? '')[1] ?? 0);
    if (!(($reply->proposal ?? null) instanceof stdClass)) {
        throw new RuntimeException("Case $id: API returned HTTP $status without a Claude proposal: " . ($reply->error ?? 'unknown'));
    }
    $proposal = $reply->proposal;
    try {
        $passed = $status === 200 && isset($reply->draft) && evaluateBrief($db, $proposal, $expectedIds);
    } catch (InvalidArgumentException | PDOException $error) {
        $passed = false;
        fwrite(STDERR, "Case $id: " . $error->getMessage() . "\n");
    }
    $results[$id] = ['brief' => $brief, 'Claude output' => $proposal, 'passed' => $passed];
    echo "Recorded API response $id (HTTP $status).\n";
}
saveBriefs($path, $results);
