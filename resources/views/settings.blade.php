@extends('layouts.app')

@section('page-title', 'Pengaturan')

@section('content')
@if(session('status'))<div class="alert green section-gap">{{ session('status') }}</div>@endif
@if(session('error'))<div class="alert red section-gap">{{ session('error') }}</div>@endif
@if($errors->any())<div class="alert red section-gap"><b>Periksa isian:</b> {{ $errors->first() }}</div>@endif

<form method="post" action="{{ route('settings.update') }}" class="stack">
    @csrf
    @method('PUT')

    <section class="card panel">
        <div class="panel-head"><div><h2>MQTT (HiveMQ)</h2><small>Broker untuk telemetry dan perintah capture ke ESP32.</small></div></div>
        <div class="stack">
            <label>Host broker <input class="input" name="mqtt_host" value="{{ old('mqtt_host', $values['mqtt_host']) }}" placeholder="xxxx.s1.eu.hivemq.cloud"></label>
            <label>Port <input class="input" type="number" name="mqtt_port" min="1" max="65535" value="{{ old('mqtt_port', $values['mqtt_port']) }}" required></label>
            <label>Username <input class="input" name="mqtt_username" value="{{ old('mqtt_username', $values['mqtt_username']) }}" autocomplete="off"></label>
            <label>Password <input class="input" type="password" name="mqtt_password" value="" autocomplete="new-password" placeholder="{{ $secretSet['mqtt_password'] ? 'Tersimpan. Kosongkan untuk tidak mengubah.' : 'Belum diisi' }}"></label>
            @if($secretSet['mqtt_password'])
                <label><input type="checkbox" name="clear_mqtt_password" value="1"> Hapus password tersimpan</label>
            @endif
            <label><input type="checkbox" name="mqtt_tls" value="1" @checked(old('mqtt_tls', $mqttTlsOn))> Gunakan TLS</label>
        </div>
    </section>

    <section class="card panel">
        <div class="panel-head"><div><h2>Trigger Capture Otomatis</h2><small>Ambang sensor untuk memicu capture &amp; klasifikasi otomatis di ESP32-CAM.</small></div></div>
        <div class="stack">
            <label><input type="checkbox" name="trigger_enabled" value="1" @checked(old('trigger_enabled', $trigger['enabled']))> Aktifkan trigger otomatis</label>
            <label>Mode trigger
                <select class="select" name="trigger_mode">
                    <option value="any" @selected(old('trigger_mode', $trigger['mode']) === 'any')>Salah satu sensor (OR) — cukup satu sensor melewati ambang</option>
                    <option value="all" @selected(old('trigger_mode', $trigger['mode']) === 'all')>Semua sensor (AND) — semua sensor terpilih harus melewati ambang</option>
                </select>
            </label>
            <label>Threshold maks suhu (°C) <input class="input" type="number" step="0.1" name="trigger_temperature_max" value="{{ old('trigger_temperature_max', $trigger['temperature_max']) }}" placeholder="kosongkan untuk abaikan suhu"></label>
            <label>Threshold maks kelembapan (%) <input class="input" type="number" step="0.1" min="0" max="100" name="trigger_humidity_max" value="{{ old('trigger_humidity_max', $trigger['humidity_max']) }}" placeholder="kosongkan untuk abaikan kelembapan"></label>
            <label>Threshold maks gas (ADC 0-65535) <input class="input" type="number" min="0" max="65535" name="trigger_gas_max" value="{{ old('trigger_gas_max', $trigger['gas_max']) }}" placeholder="kosongkan untuk abaikan gas"></label>
            <label>Durasi di atas ambang (detik) <input class="input" type="number" min="0" name="trigger_duration_sec" value="{{ old('trigger_duration_sec', $trigger['duration_sec']) }}" required></label>
            <label>Cooldown antar capture (detik) <input class="input" type="number" min="0" name="trigger_cooldown_sec" value="{{ old('trigger_cooldown_sec', $trigger['cooldown_sec']) }}" required></label>
            <label>Perangkat kamera yang di-capture
                <select class="select" name="trigger_camera_device_id">
                    <option value="">— Perangkat yang melaporkan telemetry —</option>
                    @foreach($devices as $device)
                        <option value="{{ $device->id }}" @selected(old('trigger_camera_device_id', $trigger['camera_device_id']) === $device->id)>{{ $device->name }} ({{ $device->mqtt_key }})</option>
                    @endforeach
                </select>
            </label>
            <small class="muted">Sensor boleh di ESP32 mana pun (mis. DHT22 &amp; gas di Dev Module) — ambang dievaluasi server saat telemetry masuk, lalu perintah capture dikirim ke perangkat kamera. Foto hasil capture otomatis diklasifikasi YOLO.</small>
        </div>
    </section>

    <section class="card panel">
        <div class="panel-head"><div><h2>Log Data Sensor</h2><small>Interval pencatatan riwayat sensor (halaman Log Sensor).</small></div></div>
        <div class="stack">
            <label>Interval pencatatan log (detik) <input class="input" type="number" min="1" max="86400" name="sensor_log_interval_sec" value="{{ old('sensor_log_interval_sec', $sensorInterval) }}" required></label>
            <small class="muted">Dashboard, grafik realtime, dan trigger tetap memproses setiap telemetry tanpa delay — interval ini hanya membatasi seberapa sering baris baru ditambahkan ke tabel log sensor.</small>
        </div>
    </section>

    <section class="card panel">
        <div class="panel-head"><div><h2>Telegram</h2><small>Notifikasi kondisi pisang ke chat tertentu.</small></div></div>
        <div class="stack">
            <label>Bot token <input class="input" type="password" name="telegram_bot_token" value="" autocomplete="new-password" placeholder="{{ $secretSet['telegram_bot_token'] ? 'Tersimpan. Kosongkan untuk tidak mengubah.' : 'Belum diisi' }}"></label>
            @if($secretSet['telegram_bot_token'])
                <label><input type="checkbox" name="clear_telegram_bot_token" value="1"> Hapus bot token tersimpan</label>
            @endif
            <label>Chat ID <input class="input" name="telegram_chat_id" value="{{ old('telegram_chat_id', $values['telegram_chat_id']) }}" placeholder="-1001234567890"></label>
            <small class="muted">Bot token: buat bot via @BotFather di Telegram lalu salin token-nya. Chat ID: chat dengan @userinfobot (pribadi) atau tambahkan bot ke grup lalu cek ID grup. Bot dua arah aktif saat service <code>telegram:poll</code> berjalan — kirim /help ke bot untuk daftar perintah.</small>
        </div>
    </section>

    <div class="toolbar">
        <button class="button primary" type="submit">Simpan Pengaturan</button>
    </div>
</form>

<form method="post" action="{{ route('settings.telegram-test') }}" class="section-gap">
    @csrf
    <button class="button" type="submit">Kirim Pesan Uji Telegram</button>
</form>
@endsection
