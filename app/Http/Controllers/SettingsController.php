<?php

namespace App\Http\Controllers;

use App\Models\NotificationLog;
use App\Services\RuntimeSettings;
use App\Services\TelegramNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class SettingsController extends Controller
{
    public function show(RuntimeSettings $settings): View
    {
        $values = [];
        $secretSet = [];
        foreach (array_keys(RuntimeSettings::FIELDS) as $key) {
            if (RuntimeSettings::isSecret($key)) {
                $secretSet[$key] = $settings->get($key) !== null;
            } else {
                $values[$key] = $settings->get($key) ?? (string) config(RuntimeSettings::FIELDS[$key][0]);
            }
        }

        $cameraDeviceId = $settings->get('trigger_camera_device_id');
        // Jangan tampilkan kamera milik user lain (nilai global bisa tertinggal).
        if ($cameraDeviceId !== null && ! $this->userDeviceQuery()->where('id', $cameraDeviceId)->exists()) {
            $cameraDeviceId = null;
        }

        return view('settings', [
            'values' => $values,
            'secretSet' => $secretSet,
            'mqttTlsOn' => $settings->get('mqtt_tls') !== null ? $settings->get('mqtt_tls') === '1' : (bool) config('services.mqtt.tls'),
            'trigger' => [
                'enabled' => $settings->get('trigger_enabled') === '1',
                'mode' => $settings->get('trigger_mode') ?? 'any',
                'temperature_max' => $settings->get('trigger_temperature_max'),
                'humidity_max' => $settings->get('trigger_humidity_max'),
                'gas_max' => $settings->get('trigger_gas_max'),
                'duration_sec' => $settings->get('trigger_duration_sec') ?? '10',
                'cooldown_sec' => $settings->get('trigger_cooldown_sec') ?? '600',
                'camera_device_id' => $cameraDeviceId,
            ],
            'sensorInterval' => $settings->get('sensor_log_interval_sec') ?? '60',
            'devices' => $this->userDeviceQuery()->where('device_type', 'camera')->orderBy('name')->get(['id', 'name', 'mqtt_key']),
        ]);
    }

    public function update(Request $request, RuntimeSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'mqtt_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]*$/'],
            'mqtt_port' => ['required', 'integer', 'between:1,65535'],
            'mqtt_username' => ['nullable', 'string', 'max:255'],
            'mqtt_password' => ['nullable', 'string', 'max:255'],
            'mqtt_tls' => ['nullable', 'boolean'],
            'telegram_bot_token' => ['nullable', 'string', 'max:255', 'regex:/^[0-9]*:?[A-Za-z0-9_\-]*$/'],
            'telegram_chat_id' => ['nullable', 'string', 'max:64', 'regex:/^-?[0-9]*$/'],
            'clear_mqtt_password' => ['nullable', 'boolean'],
            'clear_telegram_bot_token' => ['nullable', 'boolean'],
            'trigger_mode' => ['nullable', 'in:any,all'],
            'trigger_temperature_max' => ['nullable', 'numeric', 'between:-40,85'],
            'trigger_humidity_max' => ['nullable', 'numeric', 'between:0,100'],
            'trigger_gas_max' => ['nullable', 'integer', 'between:0,65535'],
            'trigger_duration_sec' => ['nullable', 'integer', 'between:0,86400'],
            'trigger_cooldown_sec' => ['nullable', 'integer', 'between:0,604800'],
            'trigger_camera_device_id' => ['nullable', 'uuid', Rule::exists('devices', 'id')->where('user_id', auth()->id())],
            'sensor_log_interval_sec' => ['required', 'integer', 'between:1,86400'],
        ]);

        $settings->put('mqtt_host', $data['mqtt_host'] ?? null);
        $settings->put('mqtt_port', (string) $data['mqtt_port']);
        $settings->put('mqtt_username', $data['mqtt_username'] ?? null);
        $settings->put('mqtt_tls', $request->boolean('mqtt_tls') ? '1' : '0');
        $settings->put('telegram_chat_id', $data['telegram_chat_id'] ?? null);

        // Secret: kosong = pertahankan nilai lama; centang clear = hapus.
        if ($request->boolean('clear_mqtt_password')) {
            $settings->put('mqtt_password', null);
        } elseif (($data['mqtt_password'] ?? '') !== '') {
            $settings->put('mqtt_password', $data['mqtt_password']);
        }
        if ($request->boolean('clear_telegram_bot_token')) {
            $settings->put('telegram_bot_token', null);
        } elseif (($data['telegram_bot_token'] ?? '') !== '') {
            $settings->put('telegram_bot_token', $data['telegram_bot_token']);
        }

        $settings->applyToConfig();

        $settings->put('trigger_enabled', $request->boolean('trigger_enabled') ? '1' : '0');
        $settings->put('trigger_mode', $data['trigger_mode'] ?? 'any');
        $settings->put('trigger_temperature_max', ($data['trigger_temperature_max'] ?? null) !== null ? (string) $data['trigger_temperature_max'] : null);
        $settings->put('trigger_humidity_max', ($data['trigger_humidity_max'] ?? null) !== null ? (string) $data['trigger_humidity_max'] : null);
        $settings->put('trigger_gas_max', ($data['trigger_gas_max'] ?? null) !== null ? (string) $data['trigger_gas_max'] : null);
        $settings->put('trigger_duration_sec', (string) ($data['trigger_duration_sec'] ?? 10));
        $settings->put('trigger_cooldown_sec', (string) ($data['trigger_cooldown_sec'] ?? 600));
        $settings->put('trigger_camera_device_id', $data['trigger_camera_device_id'] ?? null);
        $settings->put('sensor_log_interval_sec', (string) $data['sensor_log_interval_sec']);

        return redirect()->route('settings.show')->with('status', 'Pengaturan tersimpan.');
    }

    public function testTelegram(TelegramNotifier $notifier): RedirectResponse
    {
        $key = 'manual_test:'.now()->timestamp.':'.bin2hex(random_bytes(4));
        try {
            $log = $notifier->send('manual_test', 'settings', 'telegram', $key, 'BananaSense: uji koneksi Telegram berhasil.');
        } catch (RuntimeException) {
            return redirect()->route('settings.show')->with('error', 'Pengiriman Telegram gagal. Periksa bot token dan chat ID.');
        }

        if ($log->status === 'skipped') {
            return redirect()->route('settings.show')->with('error', 'Telegram belum dikonfigurasi. Isi bot token dan chat ID.');
        }

        return redirect()->route('settings.show')->with('status', 'Pesan uji terkirim ke Telegram.');
    }
}