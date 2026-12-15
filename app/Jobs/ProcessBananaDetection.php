<?php

namespace App\Jobs;

use App\Events\DetectionUpdated;
use App\Models\Detection;
use App\Services\AiInferenceService;
use App\Services\TelegramNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcessBananaDetection implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 150;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $detectionId)
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(AiInferenceService $ai, TelegramNotifier $telegram): void
    {
        $detection = Detection::findOrFail($this->detectionId);
        $detection->update(['status' => 'processing', 'error_message' => null]);
        DetectionUpdated::dispatch($detection);
        try {
            $result = $ai->predict($detection->original_path, $detection->id);
            DB::transaction(function () use ($detection, $result): void {
                $annotatedPath = null;
                if (is_string($result['annotated_image']['base64'] ?? null)) {
                    $decoded = base64_decode($result['annotated_image']['base64'], true);
                    if ($decoded === false || strlen($decoded) > 15 * 1024 * 1024) {
                        throw new \RuntimeException('Invalid annotated image response.');
                    }
                    $annotatedPath = 'detections/annotated/'.$detection->id.'.jpg';
                    Storage::disk('local')->put($annotatedPath, $decoded);
                }
                $detection->objects()->delete();
                foreach ($result['objects'] as $object) {
                    $detection->objects()->create(['class_id' => $object['class_id'], 'class_name' => $object['class_name'], 'confidence' => $object['confidence'], ...$object['bbox']]);
                }
                $detection->update(['status' => 'completed', 'annotated_path' => $annotatedPath, 'dominant_class' => $result['summary']['dominant_class'], 'dominant_confidence' => $result['summary']['dominant_confidence'],
                    'object_count' => $result['summary']['total_objects'], 'model_name' => $result['model']['name'], 'model_version' => $result['model']['version'], 'inference_ms' => $result['inference_ms']]);
                $detection->captureRequest?->update(['status' => 'completed', 'completed_at' => now()]);
            });
            DetectionUpdated::dispatch($detection->fresh());

            // Kirim hasil capture (gambar beranotasi + insight) ke Telegram.
            SendTelegramDetection::dispatch($detection->id);
        } catch (Throwable $exception) {
            $detection->update(['status' => 'failed', 'error_message' => 'Layanan AI gagal memproses gambar.']);
            $detection->captureRequest?->update(['status' => 'failed']);
            DetectionUpdated::dispatch($detection->fresh());
            report($exception);
            throw $exception;
        }
    }

    /**
     * Job gagal permanen setelah semua percobaan habis — tutup capture request agar perangkat tidak terkunci.
     */
    public function failed(Throwable $exception): void
    {
        $detection = Detection::find($this->detectionId);
        $detection?->captureRequest?->update(['status' => 'failed']);
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [5, 15, 30];
    }
}
