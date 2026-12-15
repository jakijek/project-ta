<?php

namespace Tests\Feature;

use App\Models\Detection;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DashboardUiTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_dashboard_shows_honest_empty_states_without_sensor_or_detection_data(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/dashboard');

        $response->assertOk()
            ->assertSee('Belum ada telemetry')
            ->assertSee('Belum ada hasil deteksi')
            ->assertDontSee('27.8');
    }

    public function test_history_uses_database_records_and_filters_by_status(): void
    {
        $user = User::factory()->create();
        Detection::create(['user_id' => $user->id, 'source' => 'manual', 'status' => 'completed', 'original_path' => 'detections/originals/one.jpg', 'dominant_class' => 'ripe', 'object_count' => 2]);
        Detection::create(['user_id' => $user->id, 'source' => 'manual', 'status' => 'failed', 'original_path' => 'detections/originals/two.jpg']);

        $response = $this->actingAs($user)->get('/detections?status=completed');

        $response->assertOk()->assertSee('ripe')->assertSee('Selesai')->assertDontSee('Gagal diproses');
    }

    public function test_private_detection_image_requires_authentication_and_returns_stored_bytes(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('detections/originals/banana.jpg', 'private-image-bytes');
        $user = User::factory()->create();
        $detection = Detection::create(['user_id' => $user->id, 'source' => 'manual', 'status' => 'completed', 'original_path' => 'detections/originals/banana.jpg']);

        $this->get(route('detections.image', [$detection, 'original']))->assertRedirect('/login');
        $this->actingAs($user)
            ->get(route('detections.image', [$detection, 'original']))
            ->assertOk()
            ->assertHeader('content-type', 'image/jpeg')
            ->assertContent('private-image-bytes');
    }

    public function test_detection_detail_renders_real_objects(): void
    {
        $user = User::factory()->create();
        $detection = Detection::create(['user_id' => $user->id, 'source' => 'manual', 'status' => 'completed', 'original_path' => 'detections/originals/banana.jpg', 'dominant_class' => 'overripe', 'dominant_confidence' => 0.924, 'object_count' => 1]);
        $detection->objects()->create(['class_id' => 2, 'class_name' => 'overripe', 'confidence' => 0.924, 'x1' => 10, 'y1' => 20, 'x2' => 120, 'y2' => 180]);

        $response = $this->actingAs($user)->get(route('detections.show', $detection));

        $response->assertOk()->assertSee('overripe')->assertSee('92.4%')->assertSee('10.000');
    }
}
