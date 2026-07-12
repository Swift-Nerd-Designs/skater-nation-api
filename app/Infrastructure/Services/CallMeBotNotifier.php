<?php

namespace App\Infrastructure\Services;

use App\Application\Ports\WhatsAppNotifierInterface;
use App\Domain\Orders\Order;

class CallMeBotNotifier implements WhatsAppNotifierInterface
{
    public function notifyNewOrder(Order $order, array $items, array $settings): void
    {
        $message = $this->buildMessage($order, $items);
        $urls    = $this->resolveTargets($settings, $message);

        if (empty($urls)) {
            log_message('info', 'CallMeBotNotifier: no recipients configured — skipping');
            return;
        }

        foreach ($urls as $url) {
            try {
                $this->send($url, $order->id);
            } catch (\Throwable $e) {
                log_message('error', "CallMeBotNotifier: send failed for order #{$order->id}: " . $e->getMessage());
            }
        }
    }

    /**
     * Build fully-qualified CallMeBot request URLs for all configured recipients.
     * Priority: (1) multi-recipient JSON list, (2) legacy phone, (3) group, (4) empty.
     *
     * @return string[]
     */
    public function resolveTargets(array $settings, string $message): array
    {
        // (1) Multi-recipient list
        $recipients = self::parseRecipients($settings['whatsapp_notify_recipients'] ?? '');
        if (!empty($recipients)) {
            return array_map(fn($r) => 'https://api.callmebot.com/whatsapp.php?' . http_build_query([
                'phone'  => $r['phone'],
                'text'   => $message,
                'apikey' => $r['apikey'],
            ]), $recipients);
        }

        $apiKey  = $settings['whatsapp_notify_apikey']   ?? '';
        $phone   = $settings['whatsapp_notify_phone']    ?? '';
        $groupId = $settings['whatsapp_notify_group_id'] ?? '';

        // (2) Legacy single phone
        if ($phone !== '' && $apiKey !== '') {
            return ['https://api.callmebot.com/whatsapp.php?' . http_build_query([
                'phone'  => $phone,
                'text'   => $message,
                'apikey' => $apiKey,
            ])];
        }

        // (3) Group
        if ($groupId !== '' && $apiKey !== '') {
            return ['https://api.callmebot.com/whatsapp-group.php?' . http_build_query([
                'groupid' => $groupId,
                'text'    => $message,
                'apikey'  => $apiKey,
            ])];
        }

        // (4) Nothing configured
        return [];
    }

    /**
     * Parse a JSON string of {"phone":"...","apikey":"..."} pairs.
     * Drops any entry missing a non-empty phone or apikey.
     *
     * @return array<int, array{phone: string, apikey: string}>
     */
    public static function parseRecipients(string $json): array
    {
        $json = trim($json);
        if ($json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        if (!is_array($decoded)) {
            log_message('warning', 'CallMeBotNotifier: whatsapp_notify_recipients is not valid JSON — ignoring');
            return [];
        }

        $valid = [];
        foreach ($decoded as $row) {
            $phone  = trim((string) ($row['phone']  ?? ''));
            $apikey = trim((string) ($row['apikey'] ?? ''));
            if ($phone !== '' && $apikey !== '') {
                $valid[] = ['phone' => $phone, 'apikey' => $apikey];
            }
        }

        return $valid;
    }

    private function buildMessage(Order $order, array $items): string
    {
        $currency = $order->currency;
        $fmt      = fn(int $cents) => (new \NumberFormatter('en-ZA', \NumberFormatter::CURRENCY))
            ->formatCurrency($cents / 100, $currency);

        $itemLines = array_map(fn($i) => sprintf(
            '%dx %s%s',
            $i['qty'],
            $i['product_name'],
            $i['variant_name'] ? " ({$i['variant_name']})" : ''
        ), $items);

        return implode("\n", [
            '🛹 *New Order #' . $order->id . '*',
            $order->firstName . ' ' . $order->lastName,
            implode("\n", $itemLines),
            'Total: ' . $fmt($order->total->amountCents),
            'Gateway: ' . ucfirst($order->paymentGateway?->value ?? 'unknown'),
        ]);
    }

    private function send(string $url, int $orderId): void
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
        ]);
        $response = curl_exec($ch);
        $curlErr  = curl_error($ch);
        $status   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErr !== '') {
            log_message('error', "CallMeBotNotifier cURL error: {$curlErr}");
        } elseif ($status >= 400) {
            log_message('error', "CallMeBotNotifier failed [{$status}]: {$response}");
        } else {
            log_message('info', "CallMeBotNotifier: order #{$orderId} notification sent");
        }
    }
}
