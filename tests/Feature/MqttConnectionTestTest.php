<?php

namespace Tests\Feature;

use App\Services\MqttConnectionTester;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MqttConnectionTestTest extends TestCase
{
    use RefreshDatabase;

    public function test_mqtt_test_requires_authentication(): void
    {
        $this->postJson(route('docs.mqtt-test'))->assertUnauthorized();
    }

    public function test_successful_round_trip_is_reported(): void
    {
        $user = User::factory()->create();
        $tester = Mockery::mock(MqttConnectionTester::class);
        $tester->shouldReceive('test')->once()->andReturn(['ok' => true, 'latency_ms' => 42, 'message' => 'Koneksi berhasil — pesan uji kembali dalam 42 ms.']);
        $this->app->instance(MqttConnectionTester::class, $tester);

        $this->actingAs($user)
            ->postJson(route('docs.mqtt-test'))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('latency_ms', 42)
            ->assertJsonPath('message', 'Koneksi berhasil — pesan uji kembali dalam 42 ms.');
    }

    public function test_failed_connection_is_reported(): void
    {
        $user = User::factory()->create();
        $tester = Mockery::mock(MqttConnectionTester::class);
        $tester->shouldReceive('test')->once()->andReturn(['ok' => false, 'latency_ms' => null, 'message' => 'Broker tidak dapat dijangkau — periksa host dan port di halaman Pengaturan.']);
        $this->app->instance(MqttConnectionTester::class, $tester);

        $this->actingAs($user)
            ->postJson(route('docs.mqtt-test'))
            ->assertOk()
            ->assertJsonPath('ok', false)
            ->assertJsonPath('latency_ms', null)
            ->assertJsonPath('message', 'Broker tidak dapat dijangkau — periksa host dan port di halaman Pengaturan.');
    }
}
