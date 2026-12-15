<?php

namespace App\Services;

use App\Jobs\SendTelegramNotification;
use App\Models\CaptureRequest;
use App\Models\Device;
use App\Models\DeviceEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Evaluasi ambang sensor dari telemetry masuk dan memicu capture otomatis
 * ke perangkat kamera (ESP32-CAM). Konfigurasi disimpan di app_settings
 * (key trigger_*) dan diatur lewat halaman /settings.
 */
class ThresholdTriggerService
{
    private function setting(string $key): ?string
    {
        $raw = DB::table('app_settings')->where('key', $key)->value('value');
        $stored = is_string($raw) ? json_decode($raw, true) : null;

        return is_string($stored) && $stored !== '' ? $stored : null;
    }

    public function isEnabled(): bool
    {
        return $this->setting('trigger_enabled') === '1';
    }

    /**
     * @param array{temperature_c: float, humidity_pct: float, gas_adc: int} $state
     */
    public function evaluate(Device $device, array $state, ?CarbonImmutable $receivedAt = null): void
    {
        try {
            $receivedAt ??= CarbonImmutable::now();

            if (! $this->isEnabled()) {
                return;
            }

            $tempMax = $this->setting('trigger_temperature_max');
            $humMax = $this->setting('trigger_humidity_max');
            $gasMax = $this->setting('trigger_gas_max');
            $configured = array_filter([
                'temperature_c' => $tempMax !== null,
                'humidity_pct' => $humMax !== null,
                'gas_adc' => $gasMax !== null,
            ]);
            if ($configured === []) {
                return;
            }

            $exceeded = [
                'temperature_c' => $tempMax !== null && $state['temperature_c'] > (float) $tempMax,
                'humidity_pct' => $humMax !== null && $state['humidity_pct'] > (float) $humMax,
                'gas_adc' => $gasMax !== null && $state['gas_adc'] > (int) $gasMax,
            ];

            $mode = $this->setting('trigger_mode') ?? 'any';
            $passes = $mode === 'all'
                ? ! in_array(false, $exceeded, true)
                : in_array(true, $exceeded, true);

            $startedKey = "trigger:started:{$device->id}";
            if (! $passes) {
                Cache::forget($startedKey);

                return;
            }

            // Durasi: nilai harus bertahan di atas ambang selama trigger_duration_sec.
            $duration = max(0, (int) ($this->setting('trigger_duration_sec') ?? 0));
            $startedAt = Cache::get($startedKey);
            if ($startedAt === null) {
                Cache::put($startedKey, $receivedAt->getTimestamp(), ($duration + 600) * 2);

                return;
            }
            if ($receivedAt->getTimestamp() - (int) $startedAt < $duration) {
                return;
            }

            // Cooldown: jangan trigger berulang dalam rentang capture_cooldown_sec.
            $cooldown = max(0, (int) ($this->setting('trigger_cooldown_sec') ?? 600));
            $lastAt = Cache::get("trigger:fired:{$device->id}");
            if ($lastAt !== null && $receivedAt->getTimestamp() - (int) $lastAt < $cooldown) {
                return;
            }

            $this->fire($device, $state, $exceeded, $receivedAt);
        } catch (Throwable $exception) {
            Log::warning('Threshold trigger evaluation failed.', [
                'device_id' => $device->id,
                'error_type' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param array{temperature_c: float, humidity_pct: float, gas_adc: int} $state
     * @param array<string, bool> $exceeded
     */
    private function fire(Device $device, array $state, array $exceeded, CarbonImmutable $receivedAt): void
    {
        Cache::put("trigger:fired:{$device->id}", $receivedAt->getTimestamp(), 86400);
        Cache::forget("trigger:started:{$device->id}");

        $cameraId = $this->setting('trigger_camera_device_id');
                $camera = $cameraId !== null
                    ? Device::query()->where('id', $cameraId)->where('user_id', $device->user_id)->first()
                    : null;
                $camera ??= $device->device_type === 'camera' ? $device : Device::query()->where('device_type', 'camera')->where('user_id', $device->user_id)->orderByDesc('last_seen_at')->first();
                $camera ??= $device;

        if (! $camera->last_seen_at || $camera->last_seen_at->lt(now()->subSeconds(30))) {
            Log::info('Threshold trigger skipped: camera device offline.', ['camera_device_id' => $camera->id]);

            return;
        }

        CaptureRequest::expireStaleFor($camera);

        $busy = $camera->captureRequests()
            ->whereIn('status', CaptureRequest::ACTIVE_STATUSES)
            ->where('expires_at', '>', now())
            ->exists();
        if ($busy) {
            Log::info('Threshold trigger skipped: camera device busy.', ['camera_device_id' => $camera->id]);

            return;
        }

        $capture = CaptureRequest::query()->create([
            'device_id' => $camera->id,
                    'user_id' => $device->user_id,
            'source' => 'threshold',
            'status' => 'requested',
            'requested_at' => $receivedAt,
            'expires_at' => $receivedAt->addMinutes(2),
        ]);

        $event = DeviceEvent::query()->create([
            'device_id' => $device->id,
            'event_id' => (string) Str::uuid(),
            'event_type' => 'threshold_exceeded',
            'severity' => 'warning',
            'payload' => [
                'device_id' => $device->mqtt_key,
                'temperature_c' => $state['temperature_c'],
                'humidity_pct' => $state['humidity_pct'],
                'gas_adc' => $state['gas_adc'],
                'exceeded' => array_keys(array_filter($exceeded)),
                'triggered_capture' => $capture->id,
            ],
            'occurred_at' => $receivedAt,
            'received_at' => $receivedAt,
        ]);

        SendTelegramNotification::dispatch(
            'threshold_exceeded',
            DeviceEvent::class,
            (string) $event->id,
            "device_event:{$event->id}:telegram",
            sprintf(
                'BananaSense: ambang sensor terlampaui (suhu %s°C, RH %s%%, gas %s). Capture otomatis dikirim.',
                $state['temperature_c'],
                $state['humidity_pct'],
                $state['gas_adc'],
            ),
        );

        try {
            app(MqttPublisher::class)->publish(
                trim((string) config('services.mqtt.base_topic'), '/')."/{$camera->mqtt_key}/command",
                [
                    'action' => 'capture',
                    'request_id' => $capture->id,
                    'source' => 'threshold',
                    'requested_at' => $capture->requested_at->toIso8601String(),
                ],
            );
        } catch (Throwable $exception) {
            $capture->update(['status' => 'failed', 'error_message' => 'MQTT publish failed: '.$exception->getMessage()]);
            Log::error('Threshold capture command publish failed.', ['request_id' => $capture->id, 'error_type' => $exception::class]);
        }
    }
}
