<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Services\DeviceConfigPushService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Signature('device:push-config {mqtt_key? : Dorong ke satu perangkat. Kosongkan untuk semua perangkat.} {--bump : Naikkan desired_version per perangkat yang berubah.}')]
#[Description('Publish konfigurasi perangkat ke firmware lewat MQTT topic /config')]
class PushDeviceConfig extends Command
{
    public function handle(DeviceConfigPushService $service): int
    {
        $service->syncFromAppSettings((bool) $this->option('bump'));

        $mqttKey = $this->argument('mqtt_key');
        if ($mqttKey !== null) {
            $device = Device::query()->where('mqtt_key', $mqttKey)->first();
            if (! $device) {
                $this->error("Device '{$mqttKey}' tidak ditemukan.");

                return self::FAILURE;
            }

            return $this->pushOne($device, $service);
        }

        $devices = Device::query()->orderBy('mqtt_key')->get();
        if ($devices->isEmpty()) {
            $this->warn('Tidak ada perangkat yang diprovisikan.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($devices as $device) {
            if ($this->pushOne($device, $service) === self::FAILURE) {
                $failed++;
            }
        }

        if ($failed > 0) {
            $this->warn("{$failed} perangkat gagal didorong konfigurasinya.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function pushOne(Device $device, DeviceConfigPushService $service): int
    {
        try {
            $payload = $service->push($device);
            $this->line("Konfigurasi terkirim ke {$device->mqtt_key}: ".json_encode($payload, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $exception) {
            Log::error('Device config push failed.', [
                'device_mqtt_key' => $device->mqtt_key,
                'error_type' => $exception::class,
                'error' => $exception->getMessage(),
            ]);
            $this->error("Gagal mendorong ke {$device->mqtt_key}: {$exception->getMessage()}");

            return self::FAILURE;
        }
    }
}