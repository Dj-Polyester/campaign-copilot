<?php
declare(strict_types=1);

final class MockLLM
{
    /**
     * Generate a segment, email subject, and message from a supported Turkish campaign brief.
     * @throws InvalidArgumentException If the brief is unsupported or its discount or time window is zero.
     */
    public function generate(string $brief, ?callable $onContent = null, ?callable $onSegment = null): array
    {
        $cities = 'İstanbul|Ankara|İzmir|Bursa|Antalya|Adana|Konya|Eskişehir|Gaziantep|Samsun';
        $brief = str_replace('’', "'", trim($brief));
        $city = null;
        $days = null;
        $discount = null;
        $suffix = "(?:\\s+Samimi ama kısa olsun\\.?)?$";
        if (preg_match("~^Son (\\d{1,3}) günde sepetine ürün ekleyip alışveriş yapmayan ($cities)'?d[ae]ki kullanıcılara %(\\d{1,2}|100) indirim hatırlatması gönder\\.?$suffix~iu", $brief, $m)) {
            [, $days, $city, $discount] = $m;
            if ((int)$days === 0 || (int)$discount === 0) {
                throw new InvalidArgumentException('Gün sayısı ve indirim sıfırdan büyük olmalı.');
            }
        } elseif (preg_match("~^($cities)'?d[ae]ki kullanıcılara yeni sezon mesajı gönder\\.?$suffix~iu", $brief, $m)) {
            $city = $m[1];
        } elseif (!preg_match("~^Tüm kullanıcılara yeni sezon mesajı gönder\\.?$suffix~iu", $brief)) {
            throw new InvalidArgumentException('MockLLM bu brief’i tanımıyor. Örneklerden birini seçebilir, şehir, gün ve indirim oranını değiştirebilirsin.');
        }

        $segment = [
            'select' => ['users.id', 'users.first_name', 'users.last_name', 'users.phone', 'users.email', 'users.sms_consent', 'users.email_consent'],
            'from' => 'users',
        ];
        if ($city !== null) {
            foreach (explode('|', $cities) as $canonical) {
                if (preg_match('~^' . $canonical . '$~iu', $city)) {
                    $city = $canonical;
                    break;
                }
            }
            $segment['where'] = ['column' => 'users.city', 'op' => '=', 'value' => $city];
        }
        if ($days !== null) {
            $cutoff = (new DateTimeImmutable())->modify("-$days days")->format(DATE_ATOM);
            /** Build a correlated count of the specified event since the brief’s cutoff. */
            $count = static fn(string $event) => ['query' => [
                'select' => [['count' => '*']], 'from' => 'user_events',
                'where' => ['and' => [
                    ['column' => 'user_events.user_id', 'op' => '=', 'value' => ['column' => 'users.id']],
                    ['and' => [
                        ['column' => 'user_events.event_type', 'op' => '=', 'value' => $event],
                        ['column' => 'user_events.occurred_at', 'op' => '>', 'value' => $cutoff],
                    ]],
                ]],
            ]];
            $segment['where'] = ['and' => [$segment['where'], ['and' => [
                ['column' => $count('cart_added'), 'op' => '>', 'value' => 0],
                ['column' => $count('purchase_completed'), 'op' => '=', 'value' => 0],
            ]]]];
        }
        $proposal = [
            'segment' => $segment,
            'subject' => $discount ? "Sepetine özel %$discount indirim" : 'Yeni sezonu keşfet',
            'message' => $discount
                ? "Merhaba {{first_name}}, sepetin seni bekliyor! %$discount indirimle favorilerini keşfet."
                : 'Merhaba {{first_name}}, yeni sezon geldi! Senin için seçtiğimiz ürünlere göz at.',
        ];
        // Simulate incremental provider output for keyless HTTP and browser tests.
        if ($onSegment !== null) $onSegment(json_decode(json_encode($segment, JSON_THROW_ON_ERROR)));
        if ($onContent !== null) {
            // Deliver a whole subject and split the message mid-word without timing gaps.
            $onContent('subject', $proposal['subject']);
            $onContent('message', substr($proposal['message'], 0, 3));
            $onContent('message', substr($proposal['message'], 3));
        }
        return $proposal;
    }
}
