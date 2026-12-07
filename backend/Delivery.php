<?php
declare(strict_types=1);

require_once __DIR__ . '/SelectQuery.php';

final class Delivery
{
    /** Use the supplied database connection for enqueueing and processing delivery jobs. */
    public function __construct(private PDO $db) {}

    /**
     * Create a campaign and enqueue personalized jobs for eligible user-channel pairs in one SQL statement.
     * @return array{campaign_id: mixed, queued: mixed} Campaign identifier and number of jobs inserted.
     */
    public function enqueue(string $subject, string $message, string $segment, ?string $emailBody = null, ?string $brief = null): array
    {
        if ($message === '' || $emailBody === '') {
            throw new InvalidArgumentException('Message must not be empty.');
        }
        [$sql, $params] = (new SelectQuery($this->db))->compileSelect($segment);
        // Escape literal percent signs and map only the supported tokens to PostgreSQL format arguments.
        $tokens = ['%' => '%%', '{{first_name}}' => '%1$s', '{{last_name}}' => '%2$s'];
        $stmt = $this->db->prepare(<<<SQL
            WITH audience AS ($sql),
            recipients AS (
                SELECT id, first_name, last_name, 'sms' AS channel FROM audience
                WHERE sms_consent AND phone <> ''
                UNION
                SELECT id, first_name, last_name, 'email' FROM audience
                WHERE email_consent AND email <> ''
            ), campaign AS (
                INSERT INTO public.campaigns(brief, segment_rule)
                VALUES (?, CAST(? AS jsonb))
                RETURNING id
            ), queued AS (
                INSERT INTO delivery.jobs(campaign_id, user_id, channel, subject, message)
                SELECT campaign.id, r.id, r.channel,
                    CASE WHEN r.channel = 'email' THEN format(CAST(? AS text), r.first_name, r.last_name) END,
                    format(CASE WHEN r.channel = 'sms' THEN CAST(? AS text) ELSE CAST(? AS text) END, r.first_name, r.last_name)
                FROM recipients r CROSS JOIN campaign ORDER BY r.id, r.channel
                ON CONFLICT (campaign_id, user_id, channel) DO NOTHING
                RETURNING 1
            )
            SELECT id AS campaign_id, (SELECT count(*) FROM queued) AS queued FROM campaign
            SQL);
        $stmt->execute([...$params, $brief ?? $message, $segment, strtr($subject, $tokens), strtr($message, $tokens), strtr($emailBody ?? $message, $tokens)]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Process one eligible job for the channel, rechecking consent and recording the provider outcome.
     * @return bool True if a job was processed, including a skipped or rescheduled job.
     */
    public function processOne(string $channel, callable $provider): bool
    {
        $this->db->beginTransaction();
        try {
            // Serialize attempts per channel, including retries and concurrent workers.
            $clock = $this->db->prepare('SELECT channel FROM delivery.channel_clock WHERE channel = ? FOR UPDATE');
            $clock->execute([$channel]);
            $stmt = $this->db->prepare(<<<'SQL'
                SELECT j.id, j.subject, j.message, j.attempts,
                    CASE WHEN j.channel = 'sms' AND u.sms_consent THEN u.phone
                         WHEN j.channel = 'email' AND u.email_consent THEN u.email END AS recipient
                FROM delivery.jobs j JOIN public.users u ON u.id = j.user_id
                JOIN delivery.channel_clock c ON c.channel = j.channel
                WHERE j.channel = ? AND j.status = 'pending' AND j.available_at <= clock_timestamp()
                  AND c.last_attempt + interval '10 milliseconds' <= clock_timestamp()
                ORDER BY j.available_at, j.id LIMIT 1 FOR UPDATE OF j FOR SHARE OF u
                SQL);
            $stmt->execute([$channel]);
            $job = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$job) {
                $this->db->commit();
                return false;
            }

            $attempts = $job['attempts'];
            $status = 'skipped';
            if ($job['recipient'] !== null && $job['recipient'] !== '') {
                $attempts++;
                $code = $provider($job);
                $status = match (true) {
                    $code === 200 => 'sent',
                    ($code === 429 || $code >= 500) && $attempts < 4 => 'pending',
                    default => 'failed',
                };
                $this->db->prepare('UPDATE delivery.channel_clock SET last_attempt = clock_timestamp() WHERE channel = ?')
                    ->execute([$channel]);
            }
            $this->db->prepare(<<<'SQL'
                UPDATE delivery.jobs SET status = ?, attempts = ?,
                    available_at = clock_timestamp() + CAST(? AS integer) * interval '1 second'
                WHERE id = ?
                SQL)->execute([$status, $attempts, 2 ** max(0, $attempts - 1), $job['id']]);
            $this->db->commit();
            return true;
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }
}

// The mock uses the worker transaction so receipt and job status commit together.
final class MockProvider
{
    /** Use the worker's database connection so mock receipts commit with job status updates. */
    public function __construct(private PDO $db) {}

    /**
     * Simulate a provider attempt and record successful deliveries in the mock inbox.
     * @param int|null $roll Optional deterministic outcome selector for tests.
     */
    public function __invoke(array $job, ?int $roll = null): int
    {
        $roll ??= random_int(1, 100);
        if ($roll <= 2) {
            return 429;
        }
        if ($roll === 3) {
            return 503;
        }
        if ($roll === 4) {
            usleep(50000);
        }
        $this->db->prepare('INSERT INTO delivery.mock_inbox(job_id, recipient, subject, message) VALUES (?, ?, ?, ?)')
            ->execute([$job['id'], $job['recipient'], $job['subject'], $job['message']]);
        return 200;
    }
}
