<?php

namespace App\Jobs;

use App\Models\Detection;
use App\Services\TelegramNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kirim hasil deteksi (gambar beranotasi + insight) ke Telegram.
 * Gagal kirim tidak boleh menggagalkan pipeline deteksi — hanya log.
 */
class SendTelegramDetection implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60, 300];

    public function __construct(public readonly string $detectionId) {}

    /**
     * Execute the job.
     */
    public function handle(TelegramNotifier $notifier): void
    {
        $detection = Detection::find($this->detectionId);
        if (! $detection || $detection->status !== 'completed') {
            return;
        }

        try {
            $notifier->sendDetectionResult($detection);
        } catch (Throwable $exception) {
            // Notifikasi gagal (mis. Telegram down) — jangan crash worker.
            Log::warning('Telegram detection notification failed permanently.', [
                'detection_id' => $this->detectionId,
                'error_type' => $exception::class,
            ]);
        }
    }
}
