<?php

namespace Tests\Feature;

use App\Jobs\ProcessBananaDetection;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DetectionUploadTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_cannot_upload_a_detection(): void
    {
        $this->post('/detections/upload', ['image' => UploadedFile::fake()->image('banana.jpg')])->assertRedirect('/login');
    }

    public function test_authenticated_user_can_queue_a_valid_image(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessBananaDetection::class]);
        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson('/detections/upload', ['image' => UploadedFile::fake()->image('banana.jpg', 640, 480)]);
        $response->assertStatus(202)->assertJson(['status' => 'queued']);
        $this->assertDatabaseHas('detections', ['user_id' => $user->id, 'source' => 'manual', 'status' => 'queued']);
        Queue::assertPushed(ProcessBananaDetection::class, fn (ProcessBananaDetection $job): bool => $job->detectionId === $response->json('detection_id'));
    }

    public function test_invalid_file_is_rejected(): void
    {
        $response = $this->actingAs(User::factory()->create())->postJson('/detections/upload', ['image' => UploadedFile::fake()->create('payload.php', 10, 'text/x-php')]);
        $response->assertUnprocessable()->assertJsonValidationErrors('image');
    }
}
