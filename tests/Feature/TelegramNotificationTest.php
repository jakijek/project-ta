<?php

namespace Tests\Feature;

use App\Services\TelegramNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class TelegramNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unconfigured_telegram_is_recorded_as_skipped(): void
    {
        config()->set('services.telegram.bot_token', null);
        config()->set('services.telegram.chat_id', null);
        Http::fake();

        $log = app(TelegramNotifier::class)->send('test', 'system', '1', 'test:1', 'Test message');

        $this->assertSame('skipped', $log->status);
        $this->assertSame('Telegram is not configured.', $log->error_message);
        Http::assertNothingSent();
    }

    public function test_success_is_sent_once_for_same_deduplication_key(): void
    {
        config()->set('services.telegram.bot_token', 'secret-token');
        config()->set('services.telegram.chat_id', '123');
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $notifier = app(TelegramNotifier::class);

        $first = $notifier->send('threshold', 'event', '9', 'event:9', 'Ambang terlampaui');
        $second = $notifier->send('threshold', 'event', '9', 'event:9', 'Ambang terlampaui');

        $this->assertSame('sent', $first->status);
        $this->assertSame($first->id, $second->id);
        $this->assertDatabaseCount('notification_logs', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => ! str_contains($request->body(), 'secret-token'));
    }

    public function test_http_failure_is_recorded_and_can_be_retried(): void
    {
        config()->set('services.telegram.bot_token', 'token');
        config()->set('services.telegram.chat_id', '123');
        Http::fake(['api.telegram.org/*' => Http::sequence()->push([], 500)->push(['ok' => true], 200)]);
        $notifier = app(TelegramNotifier::class);

        try {
            $notifier->send('threshold', 'event', '10', 'event:10', 'First');
            $this->fail('Expected Telegram delivery to fail.');
        } catch (RuntimeException) {
            $this->assertDatabaseHas('notification_logs', ['dedup_key' => 'event:10', 'status' => 'failed']);
        }

        $this->assertSame('sent', $notifier->send('threshold', 'event', '10', 'event:10', 'Retry')->status);
        Http::assertSentCount(2);
    }
}
