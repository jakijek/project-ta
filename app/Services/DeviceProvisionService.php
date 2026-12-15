<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Membuat satu set perangkat (1 node sensor + 1 node kamera) untuk satu user.
 * Satu user = satu set perangkat, dengan token upload unik per perangkat.
 */
class DeviceProvisionService
{
    /**
     * Buat set perangkat milik user. Tidak membuat duplikat bila user sudah punya.
     *
     * @return array{sensor: array{device: Device, token: string}, camera: array{device: Device, token: string}}
     */
    public function provision(User $user): array
    {
        $sensor = $this->ensureDeviceType($user, 'sensor', 'Node Sensor');
        $camera = $this->ensureDeviceType($user, 'camera', 'ESP32-CAM');

        return [
            'sensor' => array_merge($sensor, ['type' => 'sensor']),
            'camera' => array_merge($camera, ['type' => 'camera']),
        ];
    }

    /**
     * @return array{device: Device, token: string, mqtt_key: string}
     */
    private function ensureDeviceType(User $user, string $type, string $namePrefix): array
    {
        $existing = $user->devices()->where('device_type', $type)->first();
        if ($existing !== null) {
            return ['device' => $existing, 'token' => null, 'mqtt_key' => $existing->mqtt_key];
        }

        $mqttKey = $this->uniqueMqttKey($user, $type);
        $token = Str::random(64);

        $device = $user->devices()->create([
            'mqtt_key' => $mqttKey,
            'name' => $namePrefix.' '.strtoupper((string) $user->name).' ('.$type.')',
            'device_type' => $type,
            'token_hash' => Hash::make($token),
        ]);

        app(DeviceConfigPushService::class)->ensureRow($device);

        return ['device' => $device, 'token' => $token, 'mqtt_key' => $mqttKey];
    }

    /**
     * Device ID (mqtt_key) berupa UUID v4 — unik per perangkat, tidak perlu
     * pengecekan collision manual (probabilitas tabrakan UUID diabaikan,
     * unique index database tetap menjaga).
     */
    private function uniqueMqttKey(User $user, string $type): string
    {
        return (string) Str::uuid();
    }
}