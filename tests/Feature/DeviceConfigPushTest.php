<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceSetting;
use App\Services\DeviceConfigPushService;
use App\Services\MqttPublisher;
use App\Services\RuntimeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class DeviceConfigPushTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_row_seeds_migration_defaults(): void
    {
        $device = $this->device();

        $setting = app(DeviceConfigPushService::class)->ensureRow($device);

        $this->assertInstanceOf(DeviceSetting::class, $setting);
        $this->assertSame($device->id, $setting->device_id);
        $this->assertSame(550, $setting->gas_trigger_threshold);
        $this->assertSame(500, $setting->gas_reset_threshold);
        $this->assertSame(600, $setting->capture_cooldown_sec);
        $this->assertSame('pending', $setting->sync_status);
    }

    public function test_push_increments_version_and_publishes_normalized_payload(): void
    {
        $device = $this->device();
        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once()->withArgs(function (string $topic, array $payload, bool $retained): bool {
            return $retained === true
                && $topic === 'banana/device01/config'
                && $payload['version'] === 2
                && $payload['gas_trigger_threshold'] === 550
                && $payload['capture_cooldown_sec'] === 600
                && $payload['telemetry_interval_sec'] === 5;
        });
        $this->app->instance(MqttPublisher::class, $publisher);

        $payload = app(DeviceConfigPushService::class)->push($device);

        $this->assertSame(2, $payload['version']);
        $this->assertDatabaseHas('device_settings', [
            'device_id' => $device->id,
            'desired_version' => 2,
            'sync_status' => 'pending',
        ]);
    }

    public function test_sync_is_role_aware(): void
    {
        $camera = $this->device(['mqtt_key' => 'cam01', 'device_type' => 'camera']);
        $sensor = $this->device(['mqtt_key' => 'nod01', 'device_type' => 'sensor']);

        $settings = new RuntimeSettings();
        $settings->put('trigger_gas_max', '900');
        $settings->put('trigger_duration_sec', '30');
        $settings->put('trigger_cooldown_sec', '120');

        $updated = app(DeviceConfigPushService::class)->syncFromAppSettings();

        $this->assertSame(2, $updated);

        $this->assertDatabaseHas('device_settings', [
            'device_id' => $sensor->id,
            'gas_trigger_threshold' => 900,
            'gas_reset_threshold' => 900,
            'trigger_duration_sec' => 30,
            'capture_cooldown_sec' => 600, // tidak diubah untuk sensor
        ]);
        $this->assertDatabaseHas('device_settings', [
            'device_id' => $camera->id,
            'capture_cooldown_sec' => 120,
            'gas_trigger_threshold' => 550, // tetap default untuk kamera
        ]);
    }

    public function test_command_pushes_to_every_device(): void
    {
        $this->device(['mqtt_key' => 'cam01', 'device_type' => 'camera']);
        $this->device(['mqtt_key' => 'nod01', 'device_type' => 'sensor']);

        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->twice();
        $this->app->instance(MqttPublisher::class, $publisher);

        $this->artisan('device:push-config')
            ->expectsOutputToContain('cam01')
            ->expectsOutputToContain('nod01')
            ->assertSuccessful();
    }

    private function device(array $overrides = []): Device
    {
        return Device::query()->create(array_merge([
            'mqtt_key' => 'device01',
            'name' => 'ESP32 Device',
            'device_type' => 'camera',
            'token_hash' => Hash::make('test-token'),
        ], $overrides));
    }
}