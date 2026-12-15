<?php

namespace App\Services;

use App\Models\Device;
use App\Models\DeviceSetting;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Mendorong konfigurasi perangkat ke firmware melalui MQTT topic /config.
 * Kontrak payload disamakan dengan kedua firmware (ESP32-CAM & ESP32 DEV):
 * setiap firmware hanya membaca kolom yang ia perlukan dan mengabaikan sisanya.
 */
class DeviceConfigPushService
{
    /** Nilai default selaras dengan default kolom migration device_settings. */
    public function defaults(): array
    {
        return [
            'gas_trigger_threshold' => 550,
            'gas_reset_threshold' => 500,
            'trigger_duration_sec' => 10,
            'capture_cooldown_sec' => 600,
            'telemetry_interval_sec' => 5,
            'camera_resolution' => 'VGA',
            'jpeg_quality' => 12,
            'desired_version' => 1,
            'sync_status' => 'pending',
        ];
    }

    public function ensureRow(Device $device): DeviceSetting
    {
        return DeviceSetting::query()->firstOrCreate(
            ['device_id' => $device->id],
            $this->defaults(),
        );
    }

    /** @return array<int|string, mixed> Payload yang dikirim ke firmware. */
    public function payload(DeviceSetting $setting): array
    {
        return [
            'version' => (int) $setting->desired_version,
            'gas_trigger_threshold' => (int) $setting->gas_trigger_threshold,
            'gas_reset_threshold' => (int) $setting->gas_reset_threshold,
            'trigger_duration_sec' => (int) $setting->trigger_duration_sec,
            'capture_cooldown_sec' => (int) $setting->capture_cooldown_sec,
            'telemetry_interval_sec' => (int) $setting->telemetry_interval_sec,
        ];
    }

    /**
     * Dorong konfigurasi ke satu perangkat. desired_version selalu dinaikkan
     * karena firmware hanya menerapkan payload bila version lebih besar dari
     * configVersion lokal. ACK config_applied lalu menandai applied_version.
     * Payload dipublish retained agar perangkat yang offline saat push tetap
     * menerima config terbaru begitu online kembali.
     *
     * @return array<int|string, mixed> Payload yang dikirim.
     */
    public function push(Device $device): array
    {
        $setting = $this->ensureRow($device);
        $setting->increment('desired_version');
        $setting->refresh();
        $setting->update(['sync_status' => 'pending', 'updated_at' => now()]);

        $payload = $this->payload($setting);
        app(MqttPublisher::class)->publish(
            trim((string) config('services.mqtt.base_topic'), '/')."/{$device->mqtt_key}/config",
            $payload,
            true,
        );

        return $payload;
    }

    /**
     * Dorong konfigurasi ke semua perangkat. Mengembalikan hasil per perangkat
     * agar kegagalan satu perangkat tidak menghentikan perangkat lain.
     *
     * @return array<string, array{ok: bool, payload?: array<int|string, mixed>, error?: string}>
     */
    public function pushAll(): array
    {
        $results = [];
        foreach (Device::query()->orderBy('mqtt_key')->get() as $device) {
            try {
                $results[$device->mqtt_key] = ['ok' => true, 'payload' => $this->push($device)];
            } catch (Throwable $exception) {
                $results[$device->mqtt_key] = ['ok' => false, 'error' => $exception->getMessage()];
            }
        }

        return $results;
    }

    /**
     * Selaraskan nilai app_settings ke device_settings sesuai peran perangkat:
     * sensor node menerima ambang gas + durasi trigger; kamera menerima cooldown
     * capture. Nilai null di app_settings berarti jangan diubah.
     */
    public function syncFromAppSettings(bool $bumpVersion = false): int
    {
        $gas = $this->readSetting('trigger_gas_max');
        $duration = $this->readSetting('trigger_duration_sec');
        $cooldown = $this->readSetting('trigger_cooldown_sec');

        $updated = 0;
        foreach (Device::query()->get() as $device) {
            $setting = $this->ensureRow($device);
            $values = [];

            if ($device->device_type === 'sensor') {
                if ($gas !== null && (int) $setting->gas_trigger_threshold !== max(0, (int) $gas)) {
                    $values['gas_trigger_threshold'] = max(0, (int) $gas);
                }
                if ($duration !== null && (int) $setting->trigger_duration_sec !== max(0, (int) $duration)) {
                    $values['trigger_duration_sec'] = max(0, (int) $duration);
                }
            }

            if ($device->device_type === 'camera' && $cooldown !== null && (int) $setting->capture_cooldown_sec !== max(0, (int) $cooldown)) {
                $values['capture_cooldown_sec'] = max(0, (int) $cooldown);
            }

            // gas_reset_threshold mengikuti ambang trigger bila berbeda (histeresis).
            if ($device->device_type === 'sensor' && $gas !== null && isset($values['gas_trigger_threshold']) && (int) $setting->gas_reset_threshold !== max(0, (int) $gas)) {
                $values['gas_reset_threshold'] = max(0, (int) $gas);
            }

            if ($values === []) {
                continue;
            }

            if ($bumpVersion) {
                $values['desired_version'] = $setting->desired_version + 1;
            }
            $values['sync_status'] = 'pending';
            $setting->update($values);
            $updated++;
        }

        return $updated;
    }

    private function readSetting(string $key): ?string
    {
        $raw = DB::table('app_settings')->where('key', $key)->value('value');
        $stored = is_string($raw) ? json_decode($raw, true) : null;

        return is_string($stored) && $stored !== '' ? $stored : null;
    }
}