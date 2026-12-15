@extends('layouts.app')
@section('title', 'Dashboard · BananaSense')
@section('page-title', 'Dashboard')
@section('content')
@if(session('device_set'))
@php($set = session('device_set'))
<div class="alert green section-gap" data-device-set>
    <p><b>Perangkat baru dibuat otomatis.</b> Simpan kredensial ini sekarang — token hanya ditampilkan sekali.</p>
    <ul class="device-credentials">
        <li><span>Node Sensor · Device ID</span><code>{{ data_get($set, 'sensor.mqtt_key') }}</code></li>
        <li><span>Node Kamera · Device ID</span><code>{{ data_get($set, 'camera.mqtt_key') }}</code></li>
        <li><span>Node Kamera · Token</span><code>{{ data_get($set, 'camera.token') }}</code></li>
    </ul>
    <p class="muted">Panduan lengkap ada di halaman <a href="{{ route('docs.show') }}">Dokumentasi</a>.</p>
</div>
@endif
<div class="page-head">
    <div><h1>Dashboard</h1><p>Monitoring sensor dan pemeriksaan kondisi pisang.</p></div>
    @if($device)<span class="badge {{ $isOnline ? 'green' : 'gray' }}">{{ $isOnline ? 'Online' : 'Offline' }}</span>@endif
</div>
<section class="sensor-grid" aria-label="Data sensor terbaru">
    @foreach([['SUHU', $latestState?->temperature_c !== null ? number_format($latestState->temperature_c, 1).' °C' : '—', 'Temperatur', 'temperature_c'], ['KELEMBAPAN', $latestState?->humidity_pct !== null ? number_format($latestState->humidity_pct, 1).'%' : '—', 'Relative humidity', 'humidity_pct'], ['GAS / VOC', $latestState?->gas_adc ?? '—', 'ADC relatif', 'gas_adc'], ['STATUS PERANGKAT', $isOnline ? 'Online' : 'Offline', $device?->name ?? 'Belum ada perangkat', 'status']] as $metric)
    <article class="card sensor-card"><span class="kicker">{{ $metric[0] }}</span><strong data-metric="{{ $metric[3] }}">{{ $metric[1] }}</strong><small>{{ $metric[2] }}</small></article>
    @endforeach
</section>
@unless($latestState)<div class="alert amber section-gap"><b>Belum ada telemetry.</b> Hubungkan node sensor (ESP32 Dev Module + DHT22/gas) atau jalankan simulator MQTT untuk menampilkan sensor aktual.</div>@endunless

@if($device)
<section class="card panel section-gap telemetry-panel" data-telemetry-chart data-device-id="{{ $device->id }}" data-readings-url="{{ route('devices.telemetry.readings', $device) }}">
    <div class="panel-head"><div><h2>Riwayat Sensor</h2><small>Data aktual hasil downsampling per menit. <span data-live-indicator class="muted">Menghubungkan langsung…</span></small></div><label>Rentang <select data-chart-range><option value="1h">1 jam</option><option value="6h">6 jam</option><option value="24h">24 jam</option><option value="7d">7 hari</option></select></label></div>
    <div class="chart-wrap"><canvas data-chart-canvas aria-label="Grafik suhu, kelembapan, dan gas" role="img"></canvas></div>
    <p class="muted" data-chart-empty hidden>Belum ada data pada rentang ini.</p>
</section>

<div class="device-actions-grid section-gap">
    <section class="card panel" data-fan-container data-device-id="{{ $device->id }}">
        <div class="panel-head">
            <div>
                <h2>Kontrol Kipas (Relay D19)</h2>
                <small>Node sensor {{ $device->name }} · Pin D19 (GPIO 19 active LOW)</small>
            </div>
            <span class="badge {{ $fanState === 'on' ? 'green' : 'gray' }}" data-fan-badge data-device-id="{{ $device->id }}">{{ strtoupper($fanState) }}</span>
        </div>
        <form data-fan-form action="{{ route('devices.fan', $device) }}" method="post" data-device-id="{{ $device->id }}">
            @csrf
            <input type="hidden" name="state" value="{{ $fanState === 'on' ? 'off' : 'on' }}" data-fan-target-input>
            <button class="button {{ $fanState === 'on' ? 'secondary' : 'primary' }}" type="submit" @disabled(!$isOnline) data-fan-btn>
                {{ $fanState === 'on' ? 'Matikan Kipas' : 'Nyalakan Kipas' }}
            </button>
            <span class="muted" data-fan-status>{{ $isOnline ? ($fanState === 'on' ? 'Kipas sedang menyala.' : 'Kipas sedang mati.') : 'Kipas dinonaktifkan karena node sensor offline.' }}</span>
        </form>
    </section>
    @if($camera)
    <section class="card panel">
        <div class="panel-head">
            <div>
                <h2>Capture dari Perangkat</h2>
                <small>Node kamera {{ $camera->name }} via HiveMQ</small>
            </div>
            <span class="badge {{ $isCameraOnline ? 'green' : 'gray' }}">{{ $isCameraOnline ? 'Online' : 'Offline' }}</span>
        </div>
        <form data-capture-form action="{{ route('devices.capture', $camera) }}" method="post">
            @csrf
            <button class="button primary" type="submit" @disabled(!$isCameraOnline)>Minta Capture</button>
            <span class="muted" data-capture-status>{{ $isCameraOnline ? 'Kamera siap menerima perintah.' : 'Capture dinonaktifkan karena kamera offline.' }}</span>
        </form>
    </section>
    @endif
</div>
@endif

<div class="dashboard-grid section-gap"><div class="stack">
    <section class="card panel"><div class="panel-head"><div><h2>Kondisi Pisang</h2><small>Hasil pemeriksaan terbaru</small></div>@if($latestDetection)<span class="badge {{ $latestDetection->status === 'completed' ? 'green' : 'gray' }}">{{ ucfirst($latestDetection->status) }}</span>@endif</div>
    @if($latestDetection)<div class="condition"><a class="image-frame" href="{{ route('detections.show', $latestDetection) }}"><img src="{{ route('detections.image', [$latestDetection, $latestDetection->annotated_path ? 'annotated' : 'original']) }}" alt="Hasil deteksi terbaru"></a><div><span class="kicker">Kondisi</span><div class="condition-big">{{ $latestDetection->dominant_class ?? 'unknown' }}</div><p>{{ $latestDetection->dominant_confidence !== null ? number_format($latestDetection->dominant_confidence * 100, 1).'%' : 'Belum ada confidence' }} · {{ $latestDetection->object_count }} objek</p><a class="button secondary" href="{{ route('detections.show', $latestDetection) }}">Lihat Detail</a></div></div>
    @else<div class="empty"><div class="empty-icon"><img src="{{ asset('images/empty-state.png') }}" alt=""></div><h3>Belum ada hasil deteksi</h3><p>Unggah gambar pertama untuk menjalankan model YOLO lokal.</p></div>@endif</section>
</div><aside class="stack"><section class="card panel"><div class="panel-head"><div><h2>Periksa Kondisi Pisang</h2><small>Upload disimpan privat lalu diproses antrean.</small></div></div><form method="post" action="{{ route('detections.upload') }}" enctype="multipart/form-data" class="upload-form">@csrf<label class="dropzone" for="image"><b>Pilih foto pisang</b><span>JPG, PNG, atau WEBP · maksimum 10 MB</span><input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" required></label>@error('image')<p class="error-text">{{ $message }}</p>@enderror<button class="button primary" type="submit">Upload & Analisis</button></form></section>
<section class="card panel"><div class="panel-head"><h2>Aktivitas Terbaru</h2></div><div data-activity-list>@forelse($recentDetections as $item)<a class="activity" href="{{ route('detections.show', $item) }}"><span>{{ $item->created_at->timezone(config('app.timezone'))->format('H:i') }}</span><b>{{ $item->dominant_class ?? ucfirst($item->status) }}</b><small>{{ $item->source }}</small></a>@empty<p class="muted">Belum ada aktivitas.</p>@endforelse</div></section></aside></div>
@endsection
