<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\Detection;
use App\Models\CaptureRequest;
use App\Services\MqttPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bot Telegram dua arah (long polling getUpdates).
 *
 * Harus dijalankan sebagai service terus-menerus (di VPS via bananasense.sh):
 *   php artisan telegram:poll
 *
 * Perintah yang dikenal (dari chat ID yang terdaftar di pengaturan):
 *   /start, /help  — daftar perintah
 *   /status        — status semua perangkat (online/offline + sensor terakhir)
 *   /capture       — picu capture ke perangkat kamera (sama seperti tombol dashboard)
 *   /latest        — hasil deteksi terbaru (kondisi dominan + confidence)
 */
class PollTelegram extends Command
{
    protected $signature = 'telegram:poll {--once : Proses satu batch update lalu keluar}';

    protected $description = 'Jalankan bot Telegram dua arah (long polling getUpdates)';

    private const API = 'https://api.telegram.org';

    public function handle(): int
    {
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            $this->error('Telegram bot token belum diisi. Atur di halaman Pengaturan (atau TELEGRAM_BOT_TOKEN di .env).');

            return self::FAILURE;
        }

        $this->info('Telegram bot polling dimulai. Ctrl+C untuk berhenti.');
        $offset = 0;

        while (true) {
            try {
                $response = Http::asJson()
                    ->connectTimeout(10)
                    ->timeout(65) // long poll 60s
                    ->post(self::API."/bot{$token}/getUpdates", [
                        'offset' => $offset,
                        'timeout' => 60,
                        'allowed_updates' => ['message'],
                    ]);

                if (! $response->successful()) {
                    $this->warn('getUpdates gagal HTTP '.$response->status().'. Tunggu 5 detik...');
                    sleep(5);
                    continue;
                }

                foreach ($response->json('result', []) as $update) {
                    $offset = $update['update_id'] + 1;
                    $message = $update['message'] ?? null;
                    if ($message === null) {
                        continue;
                    }
                    $this->handleMessage($token, $message);
                }
            } catch (Throwable $exception) {
                Log::warning('telegram_poll_error', ['error_type' => $exception::class, 'error' => $exception->getMessage()]);
                $this->warn('Polling error: '.$exception->getMessage());
                sleep(5);
            }

            if ($this->option('once')) {
                return self::SUCCESS;
            }

            // token bisa berubah lewat halaman Pengaturan saat bot jalan
            $token = (string) config('services.telegram.bot_token');
            if ($token === '') {
                $this->warn('Bot token dihapus dari pengaturan; bot idle 10 detik...');
                sleep(10);
            }
        }
    }

    /** @param array<string, mixed> $message */
    private function handleMessage(string $token, array $message): void
    {
        $chatId = (string) ($message['chat']['id'] ?? '');
        $text = trim((string) ($message['text'] ?? ''));
        if ($text === '') {
            return;
        }

        // Hanya chat yang terdaftar (chat_id di pengaturan) yang boleh memberi perintah.
        $allowed = (string) config('services.telegram.chat_id');
        if ($allowed === '') {
            return;
        }
        if ($chatId !== $allowed) {
            $this->reply($token, $chatId, 'Chat ini tidak terdaftar di BananaSense. Atur chat ID ini di halaman Pengaturan untuk mengaktifkan bot.');
            $this->warn("Pesan dari chat tidak dikenal ({$chatId}): {$text}");

            return;
        }

        $command = strtolower(strtok($text, ' @') ?: '');
        $reply = match ($command) {
            '/start', '/help' => $this->helpText(),
            '/status' => $this->statusText(),
            '/capture' => $this->triggerCapture(),
            '/latest' => $this->latestText(),
            default => "Perintah tidak dikenal: {$command}\n\n".$this->helpText(),
        };

        $this->reply($token, $chatId, $reply);
        $this->info("Handled: {$command}");
    }

    private function helpText(): string
    {
        return "🍌 BananaSense Bot\n\n"
            ."Perintah yang tersedia:\n"
            ."/status — status semua perangkat & sensor terakhir\n"
            ."/capture — picu capture + klasifikasi sekarang\n"
            ."/latest — hasil deteksi terbaru\n\n"
            ."Hasil setiap capture otomatis dikirim ke chat ini (gambar + insight).";
    }

    private function statusText(): string
    {
        $devices = Device::query()->orderBy('name')->get();
        if ($devices->isEmpty()) {
            return 'Belum ada perangkat terdaftar.';
        }

        $lines = ['📊 Status Perangkat BananaSense', ''];
        foreach ($devices as $device) {
            $state = $device->latestState;
            $online = $device->last_seen_at && $device->last_seen_at->gte(now()->subSeconds(30));
            $lines[] = sprintf(
                '%s %s (%s · %s)',
                $online ? '🟢' : '⚪️',
                $device->name,
                $device->mqtt_key,
                $device->device_type === 'sensor' ? 'sensor' : 'kamera',
            );
            if ($state) {
                $parts = [];
                if ($state->temperature_c !== null) {
                    $parts[] = round($state->temperature_c, 1).'°C';
                }
                if ($state->humidity_pct !== null) {
                    $parts[] = 'RH '.round($state->humidity_pct, 1).'%';
                }
                if ($state->gas_adc !== null) {
                    $parts[] = 'gas '.$state->gas_adc;
                }
                if ($parts !== []) {
                    $lines[] = '   '.implode(' · ', $parts);
                }
            }
            $lines[] = '';
        }

        return implode("\n", $lines);
    }

    private function latestText(): string
    {
        $detection = Detection::query()->latest('created_at')->first();
        if (! $detection) {
            return 'Belum ada deteksi tersimpan.';
        }

        $labels = ['ripe' => 'Matang', 'overripe' => 'Terlalu Matang', 'unripe' => 'Belum Matang'];
        $class = $detection->dominant_class ?? 'unknown';
        $condition = $labels[$class] ?? ucfirst($class);
        $confidence = $detection->dominant_confidence !== null ? round($detection->dominant_confidence * 100, 1).'%' : '—';

        return "Latest detection ({$detection->created_at->timezone(config('app.timezone'))->format('d M Y H:i')}, ".ucfirst($detection->source)."):\n"
            ."Kondisi: {$condition} ({$confidence})\n"
            ."Objek: {$detection->object_count}\n"
            ."Status: {$detection->status}";
    }

    private function triggerCapture(): string
    {
        // Hanya node kamera (ESP32-CAM) yang dapat menerima perintah capture.
        $camera = Device::query()
            ->where('device_type', 'camera')
            ->whereNotNull('last_seen_at')
            ->get()
            ->filter(fn (Device $d) => $d->last_seen_at->gte(now()->subSeconds(30)))
            ->sortByDesc(fn (Device $d) => $d->last_seen_at)
            ->first();

        if (! $camera) {
            return '❌ Tidak ada perangkat kamera yang online saat ini.';
        }

        CaptureRequest::expireStaleFor($camera);

        if ($camera->captureRequests()
            ->whereIn('status', CaptureRequest::ACTIVE_STATUSES)
            ->where('expires_at', '>', now())
            ->exists()) {
            return '⏳ Perangkat sedang memproses permintaan capture lain. Coba lagi sebentar.';
        }

        $capture = CaptureRequest::query()->create([
            'device_id' => $camera->id,
            'user_id' => null,
            'source' => 'manual',
            'status' => 'requested',
            'requested_at' => now(),
            'expires_at' => now()->addMinutes(2),
        ]);

        try {
            app(MqttPublisher::class)->publish(
                trim((string) config('services.mqtt.base_topic'), '/')."/{$camera->mqtt_key}/command",
                [
                    'action' => 'capture',
                    'request_id' => $capture->id,
                    'source' => 'manual',
                    'requested_at' => $capture->requested_at->toIso8601String(),
                ],
            );
        } catch (Throwable $exception) {
            $capture->update(['status' => 'failed', 'error_message' => 'MQTT publish failed: '.$exception->getMessage()]);

            return '❌ Gagal mengirim perintah capture ke perangkat.';
        }

        return "📸 Perintah capture dikirim ke {$camera->name}. Hasil akan dikirim ke chat ini setelah klasifikasi selesai.";
    }

    private function reply(string $token, string $chatId, string $text): void
    {
        try {
            Http::asJson()->connectTimeout(5)->timeout(15)
                ->post(self::API."/bot{$token}/sendMessage", ['chat_id' => $chatId, 'text' => $text]);
        } catch (Throwable $exception) {
            Log::warning('telegram_bot_reply_failed', ['error_type' => $exception::class, 'error' => $exception->getMessage()]);
        }
    }
}
