<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceLatestState;
use App\Models\SensorReading;
use App\Services\DeviceTelemetryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DeviceTelemetryServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_updates_latest_state_and_downsamples_to_one_reading_per_minute(): void
    {
        $device = $this->sensorDevice();
        $service = app(DeviceTelemetryService::class);

        $service->ingest($device, $this->payload(seq: 1, gas: 380), CarbonImmutable::parse('2026-10-09 10:05:03', 'UTC'));
        $service->ingest($device, $this->payload(seq: 2, gas: 410), CarbonImmutable::parse('2026-10-09 10:05:59', 'UTC'));

        $this->assertSame(1, SensorReading::query()->count());
        $this->assertSame(380, SensorReading::query()->firstOrFail()->gas_adc);
        $latest = DeviceLatestState::query()->findOrFail($device->id);
        $this->assertSame(2, $latest->sequence);
        $this->assertSame(410, $latest->gas_adc);
        $this->assertSame(410, $latest->raw_payload['gas_adc']);

        $service->ingest($device, $this->payload(seq: 3, gas: 420), CarbonImmutable::parse('2026-10-09 10:06:01', 'UTC'));

        $this->assertSame(2, SensorReading::query()->count());
        $this->assertNotNull($device->fresh()->last_seen_at);
    }

    public function test_it_rejects_a_payload_with_a_mismatched_device_identity(): void
    {
        $device = $this->sensorDevice();
        $payload = $this->payload();
        $payload['device_id'] = 'another-device';

        $this->expectException(ValidationException::class);

        app(DeviceTelemetryService::class)->ingest($device, $payload);
    }

    public function test_it_rejects_out_of_range_sensor_values_without_writing_data(): void
    {
        $device = $this->sensorDevice();
        $payload = $this->payload();
        $payload['humidity_pct'] = 101;

        try {
            app(DeviceTelemetryService::class)->ingest($device, $payload);
            $this->fail('Expected validation to fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('humidity_pct', $exception->errors());
        }

        $this->assertDatabaseCount('device_latest_states', 0);
        $this->assertDatabaseCount('sensor_readings', 0);
    }

    private function device(): Device
    {
        return $this->sensorDevice();
    }

    private function sensorDevice(): Device
    {
        return Device::query()->create([
            'mqtt_key' => 'device01',
            'name' => 'ESP32-CAM 01',
            'device_type' => 'sensor',
            'token_hash' => Hash::make('test-token'),
        ]);
    }

    public function test_it_accepts_a_camera_telemetry_payload_without_sensor_fields(): void
    {
        $device = $this->cameraDevice();
        $payload = $this->payload(seq: 2);
        $payload['device_id'] = 'cam01';
        unset($payload['temperature_c'], $payload['humidity_pct'], $payload['gas_adc']);

        app(DeviceTelemetryService::class)->ingest($device, $payload, CarbonImmutable::parse('2026-10-09 10:05:03', 'UTC'));

        $latest = DeviceLatestState::query()->findOrFail($device->id);
        $this->assertSame(2, $latest->sequence);
        $this->assertNull($latest->gas_adc);
        $this->assertNull($latest->temperature_c);
        $this->assertNull($latest->humidity_pct);
        $this->assertSame(0, SensorReading::query()->count());
    }

    private function cameraDevice(): Device
    {
        return Device::query()->create([
            'mqtt_key' => 'cam01',
            'name' => 'ESP32-CAM 01',
            'device_type' => 'camera',
            'token_hash' => Hash::make('test-token'),
        ]);
    }

    private function payload(int $seq = 1, int $gas = 384): array
    {
        return [
            'device_id' => 'device01',
            'boot_id' => 'boot-001',
            'seq' => $seq,
            'temperature_c' => 27.8,
            'humidity_pct' => 72.4,
            'gas_adc' => $gas,
            'rssi_dbm' => -61,
            'uptime_s' => 8100,
            'simulation' => true,
        ];
    }
}
