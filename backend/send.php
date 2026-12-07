<?php
declare(strict_types=1);

/** CLI entry point for campaign enqueueing and the SMS/email delivery worker. */

require_once __DIR__ . '/ResponseSchema.php';
require_once __DIR__ . '/Delivery.php';

try {
    $db = new PDO(getenv('PG_DSN'), getenv('PGUSER'), getenv('PGPASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $delivery = new Delivery($db);
    if (($argv[1] ?? '') === 'worker') {
        $provider = new MockProvider($db);
        while (true) {
            $sms = $delivery->processOne('sms', $provider);
            $email = $delivery->processOne('email', $provider);
            if (!$sms && !$email) {
                usleep(10000);
            }
        }
    }
    $input = json_decode(stream_get_contents(STDIN), false, 512, JSON_THROW_ON_ERROR);
    if (!$input instanceof stdClass) {
        throw new InvalidArgumentException('Expected a campaign response object.');
    }
    validateCampaignResponse($input);
    $result = $delivery->enqueue($input->subject, $input->message, json_encode($input->segment, JSON_THROW_ON_ERROR));
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
