<?php

namespace App\Services;

use App\Events\TelemetryReceived;
use App\Models\Device;
use App\Models\DeviceLatestState;
use App\Models\SensorReading;
use App\Services\RuntimeSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DeviceTelemetryService
{
    public function __construct(
        private readonly ThresholdTriggerService $trigger,
        private readonly RuntimeSettings $settings,
    ) {}
    /** @throws ValidationException */
    public function ingest(Device $device, array $payload, ?CarbonImmutable $receivedAt = null): DeviceLatestState
    {
        $isCamera = $device->device_type === 'camera';

        $rules = [
            'device_id' => ['required', 'string', 'max:100'],
            'boot_id' => ['required', 'string', 'max:100'],
            'seq' => ['required', 'integer', 'min:0'],
            'rssi_dbm' => ['required', 'integer', 'between:-120,0'],
            'uptime_s' => ['required', 'integer', 'min:0'],
            'fan_state' => ['sometimes', 'nullable', 'in:on,off'],
            'simulation' => ['sometimes', 'boolean'],
        ];

        // ESP32-CAM (capture-only) hanya mengirim rssi/uptime; node sensor mengirim
        // suhu, kelembapan, dan gas. Kamera TIDAK menulis ke sensor_readings dan
        // TIDAK memicu evaluasi ambang.
        if ($isCamera) {
            $rules['temperature_c'] = ['nullable', 'numeric', 'between:-40,85'];
            $rules['humidity_pct'] = ['nullable', 'numeric', 'between:0,100'];
            $rules['gas_adc'] = ['nullable', 'integer', 'between:0,65535'];
        } else {
            $rules['temperature_c'] = ['required', 'numeric', 'between:-40,85'];
            $rules['humidity_pct'] = ['required', 'numeric', 'between:0,100'];
            $rules['gas_adc'] = ['required', 'integer', 'between:0,65535'];
        }

        $validated = Validator::make($payload, $rules)->validate();

        if (! hash_equals($device->mqtt_key, $validated['device_id'])) {
            throw ValidationException::withMessages(['device_id' => 'Device identity does not match the MQTT topic.']);
        }

        $receivedAt ??= CarbonImmutable::now();
        $state = [
            'temperature_c' => $validated['temperature_c'] ?? null,
            'humidity_pct' => $validated['humidity_pct'] ?? null,
            'gas_adc' => $validated['gas_adc'] ?? null,
            'rssi_dbm' => $validated['rssi_dbm'],
            'uptime_s' => $validated['uptime_s'],
            'boot_id' => $validated['boot_id'],
            'sequence' => $validated['seq'],
            'received_at' => $receivedAt,
            'raw_payload' => $validated,
        ];

        $latest = DB::transaction(function () use ($device, $state, $receivedAt, $isCamera): DeviceLatestState {
            $latest = DeviceLatestState::query()->updateOrCreate(['device_id' => $device->id], $state);

            if (! $isCamera) {
                // Log sensor dicatat dengan interval yang dapat diatur; state terbaru dan
                // event realtime tetap diperbarui di setiap telemetry agar dashboard tanpa delay.
                // Dedup menggunakan bucket yang selaras epoch agar satu bucket interval hanya
                // menyimpan satu reading (mis. per menit).
                $interval = max(1, (int) ($this->settings->get('sensor_log_interval_sec') ?: 60));
                $bucketStart = CarbonImmutable::createFromTimestamp(
                    (int) floor($receivedAt->getTimestamp() / $interval) * $interval,
                    $receivedAt->getTimezone(),
                );
                $hasRecentLog = SensorReading::query()
                    ->where('device_id', $device->id)
                    ->where('recorded_at', '>=', $bucketStart)
                    ->where('recorded_at', '<', $bucketStart->addSeconds($interval))
                    ->exists();
                if (! $hasRecentLog) {
                    SensorReading::query()->create([
                        'device_id' => $device->id,
                        'temperature_c' => $state['temperature_c'],
                        'humidity_pct' => $state['humidity_pct'],
                        'gas_adc' => $state['gas_adc'],
                        'rssi_dbm' => $state['rssi_dbm'],
                        'recorded_at' => $receivedAt,
                    ]);
                }
            }

            $device->forceFill(['last_seen_at' => $receivedAt])->save();

            if (isset($validated['fan_state'])) {
                \Illuminate\Support\Facades\Cache::put("device:{$device->id}:fan_state", $validated['fan_state'], now()->addMinutes(10));
            }

            TelemetryReceived::dispatch($device->id, [
                'temperature_c' => $state['temperature_c'],
                'humidity_pct' => $state['humidity_pct'],
                'gas_adc' => $state['gas_adc'],
                'fan_state' => $validated['fan_state'] ?? null,
                'rssi_dbm' => $state['rssi_dbm'],
                'uptime_s' => $state['uptime_s'],
                'received_at' => $receivedAt->toIso8601String(),
            ]);

            return $latest;
        });

        if (! $isCamera) {
            $this->trigger->evaluate($device, [
                'temperature_c' => (float) $state['temperature_c'],
                'humidity_pct' => (float) $state['humidity_pct'],
                'gas_adc' => (int) $state['gas_adc'],
            ], $receivedAt);
        }

        return $latest;
    }
}
