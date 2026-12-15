<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\RuntimeSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

abstract class Controller
{
    /** Query perangkat milik user yang sedang login (isolasi multi-user). */
    protected function userDeviceQuery(): Builder
    {
        return Device::query()->where('user_id', Auth::id());
    }

    /** Konfigurasi MQTT efektif (RuntimeSettings menimpa config) untuk panduan koneksi perangkat. */
    protected function mqttConfig(): array
    {
        $settings = app(RuntimeSettings::class);

        return [
            'host' => $settings->get('mqtt_host') ?? (string) config('services.mqtt.host'),
            'port' => $settings->get('mqtt_port') ?? (string) config('services.mqtt.port'),
            'username' => $settings->get('mqtt_username') ?? (string) config('services.mqtt.username'),
            'tls' => $settings->get('mqtt_tls') !== null ? $settings->get('mqtt_tls') === '1' : (bool) config('services.mqtt.tls'),
            'base_topic' => (string) config('services.mqtt.base_topic'),
            'password_set' => $settings->get('mqtt_password') !== null || (string) config('services.mqtt.password') !== '',
        ];
    }
}
