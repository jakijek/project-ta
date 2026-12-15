<?php

namespace Tests\Feature;

use App\Models\CaptureRequest;
use App\Models\Device;
use App\Models\User;
use App\Services\MqttPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DeviceCaptureTest extends TestCase
{
    use RefreshDatabase;

    public function test_capture_requires_authentication(): void
    {
        $device = $this->device();

        $this->postJson(route('devices.capture', $device))->assertUnauthorized();
    }

    public function test_offline_device_cannot_be_asked_to_capture(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id, 'last_seen_at' => now()->subMinute()]);

        $this->actingAs($user)
            ->postJson(route('devices.capture', $device))
            ->assertConflict()
            ->assertJsonPath('error.code', 'device_offline');

        $this->assertDatabaseCount('capture_requests', 0);
    }

    public function test_busy_device_rejects_duplicate_capture(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id, 'last_seen_at' => now()]);
        CaptureRequest::query()->create([
            'device_id' => $device->id,
            'user_id' => $user->id,
            'source' => 'manual',
            'status' => 'requested',
            'requested_at' => now(),
            'expires_at' => now()->addMinute(),
        ]);

        $this->actingAs($user)
            ->postJson(route('devices.capture', $device))
            ->assertConflict()
            ->assertJsonPath('error.code', 'device_busy');
    }

    public function test_expired_request_is_closed_and_no_longer_blocks_capture(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id, 'last_seen_at' => now()]);
        $stale = CaptureRequest::query()->create([
            'device_id' => $device->id,
            'user_id' => $user->id,
            'source' => 'threshold',
            'status' => 'requested',
            'requested_at' => now()->subMinutes(10),
            'expires_at' => now()->subMinutes(8),
        ]);

        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once();
        $this->app->instance(MqttPublisher::class, $publisher);

        $this->actingAs($user)
            ->postJson(route('devices.capture', $device))
            ->assertAccepted();

        $this->assertDatabaseHas('capture_requests', ['id' => $stale->id, 'status' => 'failed']);
    }

    public function test_stalled_uploaded_request_is_closed_after_safety_window(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id, 'last_seen_at' => now()]);
        $stalled = CaptureRequest::query()->create([
            'device_id' => $device->id,
            'user_id' => $user->id,
            'source' => 'manual',
            'status' => 'uploaded',
            'requested_at' => now()->subMinutes(30),
            'expires_at' => now()->subMinutes(28),
        ]);

        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once();
        $this->app->instance(MqttPublisher::class, $publisher);

        $this->actingAs($user)
            ->postJson(route('devices.capture', $device))
            ->assertAccepted();

        $this->assertDatabaseHas('capture_requests', ['id' => $stalled->id, 'status' => 'failed']);
    }

    public function test_online_device_creates_request_and_publishes_command(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id, 'last_seen_at' => now()]);
        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once()->withArgs(function (string $topic, array $payload): bool {
            return $topic === 'banana/device01/command'
                && $payload['action'] === 'capture'
                && $payload['source'] === 'manual'
                && is_string($payload['request_id']);
        });
        $this->app->instance(MqttPublisher::class, $publisher);

        $response = $this->actingAs($user)
            ->postJson(route('devices.capture', $device))
            ->assertAccepted()
            ->assertJsonPath('status', 'requested');

        $this->assertDatabaseHas('capture_requests', ['id' => $response->json('request_id'), 'device_id' => $device->id, 'status' => 'requested']);
    }

    public function test_publish_failure_is_recorded_and_reported_truthfully(): void
    {
        $user = User::factory()->create();
        $device = $this->device(['user_id' => $user->id, 'last_seen_at' => now()]);
        $publisher = Mockery::mock(MqttPublisher::class);
        $publisher->shouldReceive('publish')->once()->andThrow(new RuntimeException('broker unavailable'));
        $this->app->instance(MqttPublisher::class, $publisher);

        $this->actingAs($user)
            ->postJson(route('devices.capture', $device))
            ->assertServiceUnavailable()
            ->assertJsonPath('error.code', 'mqtt_unavailable');

        $this->assertDatabaseHas('capture_requests', ['device_id' => $device->id, 'status' => 'failed']);
    }

    private function device(array $overrides = []): Device
    {
        return Device::query()->create(array_merge([
            'mqtt_key' => 'device01',
            'name' => 'ESP32-CAM 01',
            'token_hash' => Hash::make('test-token'),
        ], $overrides));
    }
}
