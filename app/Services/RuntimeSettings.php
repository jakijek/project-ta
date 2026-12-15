<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Credential MQTT/Telegram yang diatur dari UI. Nilai rahasia dienkripsi dengan APP_KEY.
 * Override config() hanya jika ada nilai tersimpan; env tetap jadi fallback.
 */
class RuntimeSettings
{
    /** key UI => [config path, secret?] */
    public const FIELDS = [
        'mqtt_host' => ['services.mqtt.host', false],
        'mqtt_port' => ['services.mqtt.port', false],
        'mqtt_username' => ['services.mqtt.username', false],
        'mqtt_password' => ['services.mqtt.password', true],
        'mqtt_tls' => ['services.mqtt.tls', false],
        'telegram_bot_token' => ['services.telegram.bot_token', true],
        'telegram_chat_id' => ['services.telegram.chat_id', false],
    ];

    public function get(string $key): ?string
    {
        $raw = DB::table('app_settings')->where('key', $key)->value('value');
        $stored = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_string($stored) || $stored === '') {
            return null;
        }

        return self::isSecret($key) ? Crypt::decryptString($stored) : $stored;
    }

    public function put(string $key, ?string $value): void
    {
        $stored = $value === null || $value === '' ? '' : (self::isSecret($key) ? Crypt::encryptString($value) : $value);
        DB::table('app_settings')->updateOrInsert(
            ['key' => $key],
            ['value' => json_encode($stored), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    /** Terapkan nilai tersimpan ke config. Aman jika tabel belum ada (fresh install / migrate). */
    public function applyToConfig(): void
    {
        try {
            if (! Schema::hasTable('app_settings')) {
                return;
            }
            foreach (self::FIELDS as $key => [$path]) {
                $value = $this->get($key);
                if ($value !== null) {
                    config([$path => $this->cast($key, $value)]);
                }
            }
        } catch (Throwable) {
            // Pengaturan tidak terbaca (mis. APP_KEY berubah): pakai nilai env.
        }
    }

    public static function isSecret(string $key): bool
    {
        return self::FIELDS[$key][1] ?? false;
    }

    private function cast(string $key, string $value): mixed
    {
        return match ($key) {
            'mqtt_port' => (int) $value,
            'mqtt_tls' => filter_var($value, FILTER_VALIDATE_BOOL),
            default => $value,
        };
    }
}
