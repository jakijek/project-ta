<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RuntimeSettings;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_is_redirected(): void
    {
        $this->get('/settings')->assertRedirect('/login');
    }

    public function test_save_persists_and_encrypts_secrets(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/settings', [
            'mqtt_host' => 'broker.example.com',
            'mqtt_port' => 8883,
            'mqtt_username' => 'bananauser',
            'mqtt_password' => 'super-secret-pw',
            'mqtt_tls' => '1',
            'telegram_bot_token' => '123456:ABC-def',
            'telegram_chat_id' => '-1001234',
                        'sensor_log_interval_sec' => '60',
                    ])->assertRedirect('/settings');

        $settings = new RuntimeSettings();
        $this->assertSame('broker.example.com', $settings->get('mqtt_host'));
        $this->assertSame('super-secret-pw', $settings->get('mqtt_password'));
        $this->assertSame('123456:ABC-def', $settings->get('telegram_bot_token'));

        $raw = DB::table('app_settings')->where('key', 'mqtt_password')->value('value');
        $this->assertNotSame('super-secret-pw', $raw);
    }

    public function test_secret_is_never_rendered_and_blank_keeps_old_value(): void
    {
        $user = User::factory()->create();
        $settings = new RuntimeSettings();
        $settings->put('telegram_bot_token', '999:KEEPME');

        $this->actingAs($user)->get('/settings')->assertOk()->assertDontSee('999:KEEPME');

        $this->actingAs($user)->put('/settings', [
            'mqtt_port' => 8883,
            'telegram_bot_token' => '',
                    'sensor_log_interval_sec' => '60',
                ])->assertRedirect('/settings');

        $this->assertSame('999:KEEPME', $settings->get('telegram_bot_token'));
    }

    public function test_stored_values_override_config(): void
    {
        $settings = new RuntimeSettings();
        $settings->put('mqtt_host', 'stored.host.test');
        $settings->put('mqtt_port', '8884');
        $settings->put('mqtt_tls', '0');
        $settings->put('telegram_chat_id', '42');

        $settings->applyToConfig();

        $this->assertSame('stored.host.test', config('services.mqtt.host'));
        $this->assertSame(8884, config('services.mqtt.port'));
        $this->assertFalse(config('services.mqtt.tls'));
        $this->assertSame('42', config('services.telegram.chat_id'));
    }

    public function test_invalid_port_rejected(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->put('/settings', ['mqtt_port' => 99999, 'sensor_log_interval_sec' => '60'])
            ->assertSessionHasErrors('mqtt_port');
    }
}
