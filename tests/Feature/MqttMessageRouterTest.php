<?php

namespace Tests\Feature;

use App\Models\CaptureRequest;
use App\Models\Device;
use App\Models\DeviceEvent;
use App\Services\MqttMessageRouter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class MqttMessageRouterTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_routes_valid_telemetry_for_a_known_device(): void
    {
        $device = $this->device();

        app(MqttMessageRouter::class)->handle('banana/device01/telemetry', json_encode($this->telemetry(), JSON_THROW_ON_ERROR));

        $this->assertDatabaseHas('device_latest_states', ['device_id' => $device->id, 'gas_adc' => 384]);
    }

    public function test_it_rejects_unknown_devices_and_malformed_json(): void
    {
        $this->device();

        foreach ([
            ['banana/unknown/telemetry', json_encode($this->telemetry(), JSON_THROW_ON_ERROR)],
            ['banana/device01/telemetry', '{broken'],
        ] as [$topic, $payload]) {
            try {
                app(MqttMessageRouter::class)->handle($topic, $payload);
                $this->fail('Expected the MQTT message to be rejected.');
            } catch (ValidationException|\JsonException) {
                $this->assertTrue(true);
            }
        }

        $this->assertDatabaseCount('device_latest_states', 0);
    }

    public function test_capture_event_is_deduplicated_and_acknowledges_request(): void
    {
        $device = $this->device();
        $capture = CaptureRequest::query()->create([
            'device_id' => $device->id,
            'source' => 'manual',
            'status' => 'requested',
            'requested_at' => now(),
            'expires_at' => now()->addMinute(),
        ]);
        $event = [
            'device_id' => 'device01',
            'event_id' => 'evt-001',
            'event_type' => 'capture_started',
            'request_id' => $capture->id,
            'simulation' => true,
        ];
        $router = app(MqttMessageRouter::class);
        $at = CarbonImmutable::parse('2026-10-09T10:00:00Z');

        $router->handle('banana/device01/event', json_encode($event, JSON_THROW_ON_ERROR), $at);
        $router->handle('banana/device01/event', json_encode($event, JSON_THROW_ON_ERROR), $at->addSecond());

        $this->assertSame(1, DeviceEvent::query()->count());
        $this->assertSame('acknowledged', $capture->fresh()->status);
    }

    public function test_status_updates_firmware_and_only_online_refreshes_last_seen(): void
    {
        $device = $this->device();
        $router = app(MqttMessageRouter::class);
        $onlineAt = CarbonImmutable::parse('2026-10-09T10:00:00Z');

        $router->handle('banana/device01/status', json_encode([
            'device_id' => 'device01', 'status' => 'online', 'firmware_version' => '1.2.3',
        ], JSON_THROW_ON_ERROR), $onlineAt);
        $router->handle('banana/device01/status', json_encode([
            'device_id' => 'device01', 'status' => 'offline', 'firmware_version' => '1.2.3',
        ], JSON_THROW_ON_ERROR), $onlineAt->addMinute());

        $device->refresh();
        $this->assertSame('1.2.3', $device->firmware_version);
        $this->assertSame('2026-10-09 10:00:00', $device->last_seen_at->toDateTimeString());
    }

    public function test_listener_reports_not_configured_without_attempting_a_connection(): void
    {
        config()->set('services.mqtt.host', null);
        config()->set('services.mqtt.username', null);
        config()->set('services.mqtt.password', null);

        $this->artisan('mqtt:listen')
            ->expectsOutputToContain('MQTT is not configured')
            ->assertExitCode(1);
    }

    private function device(): Device
    {
        return Device::query()->create([
            'mqtt_key' => 'device01',
            'name' => 'ESP32-CAM 01',
            'token_hash' => Hash::make('test-token'),
        ]);
    }

    private function telemetry(): array
    {
        return [
            'device_id' => 'device01', 'boot_id' => 'boot-001', 'seq' => 1,
            'temperature_c' => 27.8, 'humidity_pct' => 72.4, 'gas_adc' => 384,
            'rssi_dbm' => -61, 'uptime_s' => 8100, 'simulation' => true,
        ];
    }
}
