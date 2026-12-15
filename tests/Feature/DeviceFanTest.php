<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceLatestState;
use App\Models\User;
use App\Services\MqttPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DeviceFanTest extends TestCase
{
    use RefreshDatabase;

    public function test_fan_control_requires_authentication(): void
    {
        $device = $this->createSensorDevice();

        $this->postJson(route('devices.fan', $device), ['state' => 'on'])->assertUnauthorized();
    }

    public function test_user_cannot_control_another_users_device(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $device = $this->createSensorDevice(['user_id' => $owner->id, 'last_seen_at' => now()]);

        $this->actingAs($otherUser)
            ->postJson(route('devices.fan', $device), ['state' => 'on'])
            ->assertForbidden();
    }

    public function test_only_sensor_node_supports_fan_control(): void
    {
        $user = User::factory()->create();
        $camDevice = $this->createSensorDevice([
            'user_id' => $user->id,
            'device_type' => 'camera',
            'last_seen_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('devices.fan', $camDevice), ['state' => 'on'])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_device_type');
    }

    public function test_offline_device_cannot_be_controlled(): void
    {
        $user = User::factory()->create();
        $device = $this->createSensorDevice([
            'user_id' => $user->id,
            'last_seen_at' => now()->subMinutes(2),
        ]);

        $this->actingAs($user)
            ->postJson(route('devices.fan', $device), ['state' => 'on'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'device_offline');
    }

    public function test_fan_control_publishes_mqtt_command_and_updates_state(): void
    {
        $user = User::factory()->create();
        $device = $this->createSensorDevice([
            'user_id' => $user->id,
            'last_seen_at' => now(),
        ]);

        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once()->withArgs(function (string $topic, array $payload): bool {
            return $topic === 'banana/' . 'sensor01' . '/command'
                && $payload['action'] === 'fan'
                && $payload['state'] === 'on'
                && $payload['source'] === 'manual'
                && is_string($payload['command_id']);
        });
        $this->app->instance(MqttPublisher::class, $publisher);

        $response = $this->actingAs($user)
            ->postJson(route('devices.fan', $device), ['state' => 'on'])
            ->assertOk()
            ->assertJsonPath('status', 'command_sent')
            ->assertJsonPath('fan_state', 'on');

        $this->assertEquals('on', Cache::get("device:{$device->id}:fan_state"));
        
        $latestState = DeviceLatestState::query()->where('device_id', $device->id)->first();
        $this->assertNotNull($latestState);
        $this->assertEquals('on', $latestState->raw_payload['fan_state'] ?? null);
    }

    public function test_fan_control_toggle_switches_state(): void
    {
        $user = User::factory()->create();
        $device = $this->createSensorDevice([
            'user_id' => $user->id,
            'last_seen_at' => now(),
        ]);

        Cache::put("device:{$device->id}:fan_state", 'on', 3600);

        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once()->withArgs(function (string $topic, array $payload): bool {
            return $payload['action'] === 'fan' && $payload['state'] === 'off';
        });
        $this->app->instance(MqttPublisher::class, $publisher);

        $this->actingAs($user)
            ->postJson(route('devices.fan', $device), ['state' => 'toggle'])
            ->assertOk()
            ->assertJsonPath('fan_state', 'off');

        $this->assertEquals('off', Cache::get("device:{$device->id}:fan_state"));
    }

    public function test_fan_control_handles_mqtt_failure_gracefully(): void
    {
        $user = User::factory()->create();
        $device = $this->createSensorDevice([
            'user_id' => $user->id,
            'last_seen_at' => now(),
        ]);

        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once()->andThrow(new RuntimeException('MQTT connection failed'));
        $this->app->instance(MqttPublisher::class, $publisher);

        $this->actingAs($user)
            ->postJson(route('devices.fan', $device), ['state' => 'on'])
            ->assertServiceUnavailable()
            ->assertJsonPath('error.code', 'mqtt_unavailable');
    }

    private function createSensorDevice(array $overrides = []): Device
    {
        return Device::query()->create(array_merge([
            'mqtt_key' => 'sensor01',
            'name' => 'ESP32 Node 01',
            'device_type' => 'sensor',
            'token_hash' => Hash::make('test-token'),
        ], $overrides));
    }
}
