<?php

namespace Tests\Feature;

use App\Jobs\ProcessBananaDetection;
use App\Models\CaptureRequest;
use App\Models\Device;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeviceImageApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_device_image_upload_requires_a_bearer_token(): void
    {
        $response = $this->postJson('/api/device/v1/images', []);

        $response->assertUnauthorized()->assertExactJson(['error' => ['code' => 'invalid_device_token', 'message' => 'Token perangkat tidak sah.']]);
    }

    public function test_wrong_device_token_is_rejected(): void
    {
        $device = $this->device('correct-token');

        $response = $this->withToken('wrong-token')->postJson('/api/device/v1/images', ['device_id' => $device->mqtt_key]);

        $response->assertUnauthorized();
    }

    public function test_valid_device_upload_is_stored_privately_and_queued(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessBananaDetection::class]);
        $device = $this->device('device-secret');

        $response = $this->withToken('device-secret')->post('/api/device/v1/images', [
            'device_id' => $device->mqtt_key,
            'source' => 'test',
            'image' => UploadedFile::fake()->image('banana.jpg', 640, 480),
            'temperature_c' => 27.5,
            'humidity_pct' => 71.2,
            'gas_adc' => 430,
        ], ['Accept' => 'application/json']);

        $response->assertStatus(202)->assertJson(['status' => 'queued']);
        $this->assertDatabaseHas('detections', ['device_id' => $device->id, 'source' => 'test', 'status' => 'queued']);
        $detection = $device->detections()->firstOrFail();
        $this->assertSame(['temperature_c' => 27.5, 'humidity_pct' => 71.2, 'gas_adc' => 430, 'source' => 'device_upload'], $detection->sensor_snapshot);
        Storage::disk('local')->assertExists($detection->original_path);
        Queue::assertPushed(ProcessBananaDetection::class, fn (ProcessBananaDetection $job): bool => $job->detectionId === $detection->id);
    }

    public function test_capture_request_must_belong_to_authenticated_device(): void
    {
        Storage::fake('local');
        $device = $this->device('first-secret');
        $otherDevice = $this->device('other-secret', 'device02');
        $capture = $this->capture($otherDevice);

        $response = $this->withToken('first-secret')->post('/api/device/v1/images', [
            'device_id' => $device->mqtt_key,
            'request_id' => $capture->id,
            'source' => 'manual',
            'image' => UploadedFile::fake()->image('banana.jpg'),
        ], ['Accept' => 'application/json']);

        $response->assertUnprocessable()->assertJsonPath('error.code', 'capture_request_mismatch');
    }

    public function test_duplicate_capture_upload_returns_existing_detection_without_queueing_again(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessBananaDetection::class]);
        $device = $this->device('device-secret');
        $capture = $this->capture($device);
        $payload = ['device_id' => $device->mqtt_key, 'request_id' => $capture->id, 'source' => 'manual', 'image' => UploadedFile::fake()->image('banana.jpg')];

        $first = $this->withToken('device-secret')->post('/api/device/v1/images', $payload, ['Accept' => 'application/json']);
        $second = $this->withToken('device-secret')->post('/api/device/v1/images', [...$payload, 'image' => UploadedFile::fake()->image('banana.jpg')], ['Accept' => 'application/json']);

        $second->assertStatus(202)->assertJson(['detection_id' => $first->json('detection_id'), 'status' => 'queued']);
        $this->assertDatabaseCount('detections', 1);
        Queue::assertPushed(ProcessBananaDetection::class, 1);
    }

    private function device(string $token, string $mqttKey = 'device01'): Device
    {
        return Device::create(['mqtt_key' => $mqttKey, 'name' => strtoupper($mqttKey), 'token_hash' => Hash::make($token)]);
    }

    private function capture(Device $device): CaptureRequest
    {
        return CaptureRequest::create(['device_id' => $device->id, 'source' => 'manual', 'status' => 'pending', 'requested_at' => now(), 'expires_at' => now()->addMinute()]);
    }
}
