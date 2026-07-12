<?php

namespace Tests\Feature\Shop;

use App\Infrastructure\Services\CallMeBotNotifier;
use Tests\Support\FeatureTestCase;

class WhatsAppNotifierTest extends FeatureTestCase
{
    public function test_parse_recipients_returns_valid_pairs_only(): void
    {
        $json = json_encode([
            ['phone' => '+27821234567', 'apikey' => 'key1'],
            ['phone' => '', 'apikey' => 'key2'],           // missing phone — dropped
            ['phone' => '+27829999999'],                    // missing apikey — dropped
            ['phone' => '+27825555555', 'apikey' => 'key3'],
        ]);

        $result = CallMeBotNotifier::parseRecipients($json);

        $this->assertCount(2, $result);
        $this->assertSame('+27821234567', $result[0]['phone']);
        $this->assertSame('key3', $result[1]['apikey']);
    }

    public function test_parse_recipients_handles_empty_and_malformed_json(): void
    {
        $this->assertSame([], CallMeBotNotifier::parseRecipients(''));
        $this->assertSame([], CallMeBotNotifier::parseRecipients('not-json{'));
        $this->assertSame([], CallMeBotNotifier::parseRecipients('"a string"'));
    }

    public function test_resolve_targets_prefers_recipients_list(): void
    {
        $notifier = new CallMeBotNotifier();
        $settings = [
            'whatsapp_notify_recipients' => json_encode([
                ['phone' => '+27821111111', 'apikey' => 'k1'],
                ['phone' => '+27822222222', 'apikey' => 'k2'],
            ]),
            'whatsapp_notify_phone'    => '+27820000000', // legacy — must be ignored
            'whatsapp_notify_apikey'   => 'legacy',
            'whatsapp_notify_group_id' => 'group123',
        ];

        $urls = $notifier->resolveTargets($settings, 'hello');

        $this->assertCount(2, $urls);
        $this->assertStringContainsString('whatsapp.php', $urls[0]);
        $this->assertStringContainsString(urlencode('+27821111111'), $urls[0]);
        $this->assertStringContainsString('apikey=k2', $urls[1]);
        $this->assertStringNotContainsString('group123', implode(' ', $urls));
    }

    public function test_resolve_targets_falls_back_to_legacy_phone_then_group(): void
    {
        $notifier = new CallMeBotNotifier();

        // Legacy single phone
        $urls = $notifier->resolveTargets([
            'whatsapp_notify_phone'  => '+27820000000',
            'whatsapp_notify_apikey' => 'legacy',
        ], 'hello');
        $this->assertCount(1, $urls);
        $this->assertStringContainsString('whatsapp.php', $urls[0]);

        // Group only
        $urls = $notifier->resolveTargets([
            'whatsapp_notify_apikey'   => 'legacy',
            'whatsapp_notify_group_id' => 'group123',
        ], 'hello');
        $this->assertCount(1, $urls);
        $this->assertStringContainsString('whatsapp-group.php', $urls[0]);

        // Nothing configured
        $this->assertSame([], $notifier->resolveTargets([], 'hello'));
    }
}
