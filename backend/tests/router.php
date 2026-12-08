<?php
declare(strict_types=1);
require_once __DIR__ . '/MockLLM.php';

// Test-only inputs exercise actual validation and correction at the HTTP boundary.
final class FixtureCampaignModel
{
    /** Return a deterministic valid proposal or a repeatable validation failure. */
    public function generate(string $brief, ?callable $content, ?callable $segment, ?array &$failed, ?string $feedback): array
    {
        $mock = new MockLLM();
        if (!in_array($brief, ['invalid segment', 'invalid copy', 'repair copy'], true)) {
            return $mock->generate($brief, $content, $segment);
        }
        $city = "Ankara'daki kullanıcılara yeni sezon mesajı gönder.";
        if ($brief === 'repair copy' && $feedback !== null) return $mock->generate($city, $content, $segment);
        $result = $mock->generate($city);
        if ($brief === 'invalid segment') $result['segment'] = 'SELECT * FROM users';
        else {
            $result['subject'] = str_repeat('x', 81);
            if ($content) $content('subject', 'Rejected subject ');
        }
        return $result;
    }
}
$campaignModel = new FixtureCampaignModel();
return require dirname(__DIR__) . '/web.php';
