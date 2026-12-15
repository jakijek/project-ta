<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DeviceConfigPushService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

#[Signature('device:provision {mqtt_key? : Device ID. Kosongkan untuk UUID otomatis.} {--name=ESP32-CAM 01} {--type= : Device type: camera or sensor} {--hardware-id=} {--rotate : Replace the token of an existing device}')]
#[Description('Create a BananaSense device and print its upload token once')]
class ProvisionDevice extends Command
{
    public function handle(): int
    {
        $mqttKey = (string) ($this->argument('mqtt_key') ?: Str::uuid());
        if (! preg_match('/^[a-zA-Z0-9_-]{1,100}$/', $mqttKey)) {
            $this->error('mqtt_key may contain only letters, numbers, underscores, and hyphens.');

            return self::FAILURE;
        }

        $device = Device::query()->where('mqtt_key', $mqttKey)->first();
        if ($device && ! $this->option('rotate')) {
            $this->error('Device already exists. Use --rotate to issue a new token.');

            return self::FAILURE;
        }

        $type = (string) ($this->option('type') ?: 'camera');
        if (! in_array($type, ['camera', 'sensor'], true)) {
            $this->error('type must be "camera" or "sensor".');

            return self::FAILURE;
        }

        $token = Str::random(64);
        $device ??= new Device;
        $device->forceFill([
            'mqtt_key' => $mqttKey,
            'name' => (string) $this->option('name'),
            'device_type' => $type,
            'hardware_id' => $this->option('hardware-id') ?: $device->hardware_id,
            'token_hash' => Hash::make($token),
        ])->save();

        app(DeviceConfigPushService::class)->ensureRow($device);

        $this->info("Device {$mqttKey} ({$type}) provisioned.");
        $this->warn('Copy this token now; it will not be shown again:');
        $this->line($token);

        return self::SUCCESS;
    }
}
