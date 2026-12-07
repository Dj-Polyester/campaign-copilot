<?php
declare(strict_types=1);

final class MessageValidator
{
    /** Build expected deliveries keyed by user and channel after checking consent and personalizing the templates. */
    public static function expectedDeliveries(array $rows, array $response): array
    {
        $jobs = [];
        foreach ($rows as $user) {
            $tokens = ['{{first_name}}' => $user['first_name'], '{{last_name}}' => $user['last_name']];
            foreach (['sms' => 'phone', 'email' => 'email'] as $channel => $address) {
                if (!$user[$channel . '_consent'] || $user[$address] === null || $user[$address] === '') {
                    continue;
                }
                $jobs[$user['id'] . '/' . $channel] = [
                    'recipient' => $user[$address],
                    'subject' => $channel === 'email' ? strtr($response['subject'], $tokens) : null,
                    'message' => strtr($response['message'], $tokens),
                ];
            }
        }
        ksort($jobs);
        return $jobs;
    }

    /** Return the expected enqueue outcome after checking personalized SMS and email subject lengths. */
    public static function expectedOutcome(array $jobs): string
    {
        foreach ($jobs as $job) {
            $text = $job['subject'] ?? $job['message'];
            $limit = $job['subject'] === null ? 160 : 80;
            if (preg_match_all('/./us', $text) > $limit) {
                return '23514';
            }
        }
        return 'accepted';
    }
}
