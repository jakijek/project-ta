<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\SensorReading;
use App\Models\User;
use App\Services\DeviceTelemetryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeviceTelemetryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_telemetry_endpoints_require_authentication(): void
    {
        $device = $this->device();

        $this->getJson(route('devices.telemetry.latest', $device))->assertUnauthorized();
        $this->getJson(route('devices.telemetry.readings', $device))->assertUnauthorized();
    }

    public function test_latest_returns_real_state_and_online_status(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id]);
        app(DeviceTelemetryService::class)->ingest($device, $this->payload(), CarbonImmutable::now());

        $this->actingAs($user)
            ->getJson(route('devices.telemetry.latest', $device))
            ->assertOk()
            ->assertJsonPath('device.online', true)
            ->assertJsonPath('telemetry.gas_adc', 384)
            ->assertJsonPath('telemetry.sequence', 7);
    }

    public function test_readings_respect_range_and_reject_unknown_range(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id]);
        SensorReading::query()->create(['device_id' => $device->id, 'gas_adc' => 300, 'recorded_at' => now()->subHours(2)]);
        SensorReading::query()->create(['device_id' => $device->id, 'gas_adc' => 400, 'recorded_at' => now()->subMinutes(30)]);

        $this->actingAs($user)
            ->getJson(route('devices.telemetry.readings', [$device, 'range' => '1h']))
            ->assertOk()
            ->assertJsonCount(1, 'readings')
            ->assertJsonPath('readings.0.gas_adc', 400);

        $this->actingAs($user)
            ->getJson(route('devices.telemetry.readings', [$device, 'range' => '30d']))
            ->assertUnprocessable();
    }

    private function device(array $attributes = []): Device
    {
        return Device::query()->create(array_merge(['mqtt_key' => 'device01', 'name' => 'ESP32-CAM 01', 'token_hash' => Hash::make('token')], $attributes));
    }

    private function payload(): array
    {
        return [
            'device_id' => 'device01', 'boot_id' => 'boot-001', 'seq' => 7,
            'temperature_c' => 27.8, 'humidity_pct' => 72.4, 'gas_adc' => 384,
            'rssi_dbm' => -61, 'uptime_s' => 8100,
        ];
    }
}
