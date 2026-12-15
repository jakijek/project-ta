<?php

namespace Tests\Feature;

use App\Jobs\ProcessBananaDetection;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DeviceTokenRotationTest extends TestCase
{
    use RefreshDatabase;

    public function test_rotate_token_requires_authentication(): void
    {
        $device = $this->camera();

        $this->post(route('devices.rotate-token', $device))->assertRedirect(route('login'));
    }

    public function test_rotate_token_is_forbidden_for_other_users_device(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $device = $this->camera(['user_id' => $owner->id, 'token_hash' => Hash::make('old-token')]);

        $this->actingAs($intruder)
            ->post(route('devices.rotate-token', $device))
            ->assertForbidden();

        $this->assertTrue(Hash::check('old-token', $device->refresh()->token_hash));
    }

    public function test_sensor_device_rejects_token_rotation(): void
    {
        $user = User::factory()->create();
        $device = $this->camera(['user_id' => $user->id, 'device_type' => 'sensor', 'token_hash' => Hash::make('old-token')]);

        $response = $this->actingAs($user)->post(route('devices.rotate-token', $device));

        $response->assertRedirect(route('devices.index'));
        $this->assertTrue(Hash::check('old-token', $device->refresh()->token_hash));
        $this->assertStringContainsString('tidak memakai token', session('status'));
    }

    public function test_rotating_camera_token_shows_new_token_once_and_invalidates_old(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessBananaDetection::class]);
        $user = User::factory()->create();
        $device = $this->camera(['user_id' => $user->id, 'token_hash' => Hash::make('old-token')]);

        $response = $this->actingAs($user)->post(route('devices.rotate-token', $device));

        $response->assertRedirect(route('devices.index'));
        $rotated = session('device_token_rotated');
        $this->assertNotNull($rotated);
        $this->assertSame($device->mqtt_key, $rotated['mqtt_key']);
        $this->assertSame(64, strlen($rotated['token']));
        $this->assertFalse(Hash::check('old-token', $device->refresh()->token_hash));
        $this->assertTrue(Hash::check($rotated['token'], $device->refresh()->token_hash));

        // Token baru tampil sekali di halaman perangkat, lalu hilang saat dimuat ulang.
        $this->followingRedirects()
            ->get(route('devices.index'))
            ->assertOk()
            ->assertSee($rotated['token'], false);
        $this->get(route('devices.index'))->assertOk()->assertDontSee($rotated['token'], false);

        // Token lama ditolak, token baru diterima untuk upload citra.
        $this->withToken('old-token')
            ->postJson('/api/device/v1/images', ['device_id' => $device->mqtt_key])
            ->assertUnauthorized();
        $this->withToken($rotated['token'])
            ->post('/api/device/v1/images', [
                'device_id' => $device->mqtt_key,
                'source' => 'test',
                'image' => UploadedFile::fake()->image('banana.jpg', 640, 480),
            ], ['Accept' => 'application/json'])
            ->assertStatus(202);
    }

    public function test_docs_page_shows_connection_guide_with_mqtt_credentials(): void
    {
        $user = User::factory()->create();
        $this->camera(['user_id' => $user->id, 'mqtt_key' => 'user_camera']);
        $this->camera(['user_id' => $user->id, 'device_type' => 'sensor', 'mqtt_key' => 'user_sensor']);

        config(['services.mqtt.host' => 'test.hivemq.cloud', 'services.mqtt.port' => 8883, 'services.mqtt.username' => 'bananasense']);

        $this->actingAs($user)
            ->get(route('docs.show'))
            ->assertOk()
            ->assertSee('Kredensial MQTT')
            ->assertSee('test.hivemq.cloud')
            ->assertSee('8883')
            ->assertSee('bananasense')
            ->assertSee('user_camera')
            ->assertSee('user_sensor');

        $this->actingAs($user)
            ->get(route('devices.index'))
            ->assertOk()
            ->assertSee('Buat Ulang Token')
            ->assertSee('Panduan Koneksi');
    }

    private function camera(array $overrides = []): Device
    {
        return Device::query()->create(array_merge([
            'mqtt_key' => 'device01',
            'name' => 'ESP32-CAM 01',
            'device_type' => 'camera',
            'token_hash' => Hash::make('test-token'),
        ], $overrides));
    }
}
