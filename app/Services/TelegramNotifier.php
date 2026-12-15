<?php

namespace App\Services;

use App\Models\Detection;
use App\Models\NotificationLog;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class TelegramNotifier
{
    public function send(string $eventType, string $referenceType, string $referenceId, string $dedupKey, string $message): NotificationLog
    {
        $notification = NotificationLog::query()->firstOrCreate(
            ['dedup_key' => $dedupKey],
            ['event_type' => $eventType, 'reference_type' => $referenceType, 'reference_id' => $referenceId, 'channel' => 'telegram', 'status' => 'pending'],
        );
        if (! $notification->wasRecentlyCreated && in_array($notification->status, ['pending', 'sent', 'skipped'], true)) {
            return $notification;
        }

        $token = (string) config('services.telegram.bot_token');
        $chatId = (string) config('services.telegram.chat_id');
        if ($token === '' || $chatId === '') {
            $notification->update(['status' => 'skipped', 'error_message' => 'Telegram is not configured.']);
            Log::info('telegram_notification_skipped', ['dedup_key' => $dedupKey, 'event_type' => $eventType, 'reason' => 'not_configured']);

            return $notification->refresh();
        }

        try {
            Http::asJson()->timeout(10)->connectTimeout(5)
                ->post("https://api.telegram.org/bot{$token}/sendMessage", ['chat_id' => $chatId, 'text' => $message])
                ->throw();
            $notification->update(['status' => 'sent', 'sent_at' => now(), 'error_message' => null]);
            Log::info('telegram_notification_sent', ['dedup_key' => $dedupKey, 'event_type' => $eventType]);
        } catch (RequestException $exception) {
            $notification->update(['status' => 'failed', 'error_message' => 'Telegram returned HTTP '.$exception->response->status().'.']);
            Log::warning('telegram_notification_failed', ['dedup_key' => $dedupKey, 'event_type' => $eventType, 'status_code' => $exception->response->status()]);
            throw new RuntimeException('Telegram delivery failed.', previous: $exception);
        } catch (Throwable $exception) {
            $notification->update(['status' => 'failed', 'error_message' => 'Telegram connection failed.']);
            Log::warning('telegram_notification_failed', ['dedup_key' => $dedupKey, 'event_type' => $eventType, 'error_type' => $exception::class]);
            throw new RuntimeException('Telegram delivery failed.', previous: $exception);
        }

        return $notification->refresh();
    }

    /**
     * Kirim hasil deteksi (gambar beranotasi + insight) ke chat utama Telegram.
     * Dipanggil setelah ProcessBananaDetection selesai.
     */
    public function sendDetectionResult(Detection $detection): ?NotificationLog
    {
        $dedupKey = "detection:{$detection->id}:telegram";
        $notification = NotificationLog::query()->firstOrCreate(
            ['dedup_key' => $dedupKey],
            ['event_type' => 'detection_result', 'reference_type' => Detection::class, 'reference_id' => $detection->id, 'channel' => 'telegram', 'status' => 'pending'],
        );
        if (! $notification->wasRecentlyCreated && in_array($notification->status, ['sent', 'pending'], true)) {
            return $notification;
        }

        $token = (string) config('services.telegram.bot_token');
        $chatId = (string) config('services.telegram.chat_id');
        if ($token === '' || $chatId === '') {
            $notification->update(['status' => 'skipped', 'error_message' => 'Telegram is not configured.']);
            Log::info('telegram_detection_skipped', ['detection_id' => $detection->id, 'reason' => 'not_configured']);

            return $notification->refresh();
        }

        try {
            $caption = $this->buildDetectionCaption($detection);
            $photo = $detection->annotated_path ?? $detection->original_path;
            if ($photo && Storage::disk('local')->exists($photo)) {
                $response = Http::timeout(30)->connectTimeout(5)
                    ->attach('photo', Storage::disk('local')->get($photo), 'detection.jpg')
                    ->post("https://api.telegram.org/bot{$token}/sendPhoto", [
                        'chat_id' => $chatId,
                        'caption' => $caption,
                        'parse_mode' => 'HTML',
                    ]);
            } else {
                $response = Http::asJson()->timeout(10)->connectTimeout(5)
                    ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                        'chat_id' => $chatId,
                        'text' => $caption,
                        'parse_mode' => 'HTML',
                    ]);
            }
            $response->throw();
            $notification->update(['status' => 'sent', 'sent_at' => now(), 'error_message' => null]);
            Log::info('telegram_detection_sent', ['detection_id' => $detection->id]);
        } catch (RequestException $exception) {
            $notification->update(['status' => 'failed', 'error_message' => 'Telegram returned HTTP '.$exception->response->status().'.']);
            Log::warning('telegram_detection_failed', ['detection_id' => $detection->id, 'status_code' => $exception->response->status(), 'body' => $exception->response->body()]);
            throw new RuntimeException('Telegram detection delivery failed.', previous: $exception);
        } catch (Throwable $exception) {
            $notification->update(['status' => 'failed', 'error_message' => 'Telegram connection failed.']);
            Log::warning('telegram_detection_failed', ['detection_id' => $detection->id, 'error_type' => $exception::class]);
            throw new RuntimeException('Telegram detection delivery failed.', previous: $exception);
        }

        return $notification->refresh();
    }

    /**
     * Caption insight deteksi: kondisi dominan, confidence, objek, sensor.
     */
    private function buildDetectionCaption(Detection $detection): string
    {
        $labels = [
            'ripe' => 'Matang',
            'overripe' => 'Terlalu Matang',
            'unripe' => 'Belum Matang',
        ];
        $class = $detection->dominant_class ?? 'unknown';
        $condition = $labels[$class] ?? ucfirst($class);
        $confidence = $detection->dominant_confidence !== null
            ? round($detection->dominant_confidence * 100, 1).'%'
            : '—';

        $lines = [
            '🍌 <b>Hasil Deteksi BananaSense</b>',
            '',
            "Kondisi dominan: <b>{$condition}</b> (confidence {$confidence})",
            'Total objek: <b>'.(int) $detection->object_count.'</b>',
        ];

        $perClass = $detection->objects()
            ->get()
            ->groupBy('class_name')
            ->map(fn ($rows, $name) => $name.' ×'.$rows->count())
            ->implode(', ');
        if ($perClass !== '') {
            $lines[] = "Rincian: {$perClass}";
        }

        $snapshot = $detection->sensor_snapshot ?? [];
        if ($snapshot !== []) {
            $parts = [];
            if (isset($snapshot['temperature_c'])) {
                $parts[] = 'suhu '.round((float) $snapshot['temperature_c'], 1).'°C';
            }
            if (isset($snapshot['humidity_pct'])) {
                $parts[] = 'RH '.round((float) $snapshot['humidity_pct'], 1).'%';
            }
            if (isset($snapshot['gas_adc'])) {
                $parts[] = 'gas '.$snapshot['gas_adc'];
            }
            if ($parts !== []) {
                $lines[] = 'Sensor saat capture: '.implode(', ', $parts);
            }
        }

        $lines[] = '';
        $lines[] = 'Sumber: '.ucfirst($detection->source).' · '.optional($detection->created_at)->timezone(config('app.timezone'))->format('d M Y H:i');

        return implode("\n", $lines);
    }
}
