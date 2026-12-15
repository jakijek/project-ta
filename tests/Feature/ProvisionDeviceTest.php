<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\User;
use App\Services\DeviceProvisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ProvisionDeviceTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_provisions_device_without_storing_plaintext_token(): void
    {
        $this->artisan('device:provision device01 --name="ESP32-CAM 01" --hardware-id=banana-device-01')
            ->expectsOutputToContain('Device device01 (camera) provisioned.')
            ->assertSuccessful();

        $device = Device::query()->sole();
        $this->assertSame('device01', $device->mqtt_key);
        $this->assertSame('banana-device-01', $device->hardware_id);
        $this->assertNotSame('', $device->token_hash);
        $this->assertStringStartsWith('$2y$', $device->token_hash);
        $this->assertDatabaseHas('device_settings', ['device_id' => $device->id]);
    }

    public function test_command_generates_uuid_when_mqtt_key_omitted(): void
    {
        $this->artisan('device:provision --name="ESP32-CAM 01"')
            ->expectsOutputToContain('provisioned.')
            ->assertSuccessful();

        $device = Device::query()->sole();
        $this->assertTrue(Str::isUuid($device->mqtt_key), "Expected UUID mqtt_key, got: {$device->mqtt_key}");
        $this->assertNotSame('', $device->token_hash);
    }

    public function test_existing_device_requires_explicit_rotation(): void
    {
        $this->artisan('device:provision device01')->assertSuccessful();

        $this->artisan('device:provision device01')
            ->expectsOutputToContain('Device already exists')
            ->assertFailed();

        $this->assertDatabaseCount('devices', 1);
    }

    public function test_registration_provisions_uuid_device_ids(): void
    {
        $user = User::factory()->create(['name' => 'Harun Ar Rasyid']);

        $service = app(DeviceProvisionService::class);
        $set = $service->provision($user);

        $this->assertTrue(Str::isUuid($set['sensor']['mqtt_key']));
        $this->assertTrue(Str::isUuid($set['camera']['mqtt_key']));
        $this->assertNotSame($set['sensor']['mqtt_key'], $set['camera']['mqtt_key']);    }
}
