@extends('layouts.app')

@section('title', 'Perangkat · BananaSense')
@section('page-title', 'Perangkat')

@section('content')
@if(session('device_token_rotated'))
@php($rotated = session('device_token_rotated'))
<div class="alert green section-gap" data-device-token-rotated>
    <p><b>Token {{ data_get($rotated, 'name') }} berhasil dibuat ulang.</b> Simpan token ini sekarang — hanya ditampilkan sekali.</p>
    <ul class="device-credentials">
        <li><span>Device ID</span><code>{{ data_get($rotated, 'mqtt_key') }}</code></li>
        <li><span>Token</span><code>{{ data_get($rotated, 'token') }}</code></li>
    </ul>
    <p class="muted">Masukkan token ini ke firmware ESP32-CAM (Device Token) lalu restart perangkat. Token lama langsung tidak berlaku.</p>
</div>
@endif
@if(session('status'))
<div class="alert amber section-gap">{{ session('status') }}</div>
@endif
<div class="page-head">
    <div>
        <h1>Perangkat</h1>
        <p>Node sensor dan node kamera pada akun Anda.</p>
    </div>
    <div class="page-actions">
        <a class="button secondary" href="{{ route('docs.show') }}">ⓘ Panduan Koneksi</a>
        <a class="button secondary" href="{{ route('anomalies.export') }}">⤓ Export Anomali</a>
    </div>
</div>

@php($cameras = $devices->where('device_type', 'camera'))
@php($sensors = $devices->where('device_type', 'sensor'))

@if($devices->isEmpty())
    <div class="card table-card">
        <div class="empty">
            <div class="empty-icon"><img src="{{ asset('images/empty-state.png') }}" alt=""></div>
            <h2>Belum ada perangkat</h2>
            <p>Perangkat dibuat otomatis saat pendaftaran akun.</p>
            <a class="button secondary" href="{{ route('docs.show') }}">Baca panduan koneksi</a>
        </div>
    </div>
@else
    @if($sensors->isNotEmpty())
    <section class="card table-card">
        <div class="panel-head">
            <div><h2>Node Sensor <span class="badge blue">ESP32 Dev Module</span></h2></div>
        </div>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Perangkat</th>
                        <th>Status</th>
                        <th>Terakhir aktif</th>
                        <th>Suhu</th>
                        <th>Kelembapan</th>
                        <th>Gas</th>
                        <th>Kipas (D19)</th>
                        <th>RSSI</th>
                        <th>Uptime</th>
                        <th>Firmware</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($sensors as $device)
                        @php($state = $device->latestState)
                        @php($online = $device->last_seen_at?->gte(now()->subSeconds(20)))
                        @php($fan = $state?->raw_payload['fan_state'] ?? \Illuminate\Support\Facades\Cache::get("device:{$device->id}:fan_state", 'off'))
                        <tr>
                            <td><b>{{ $device->name }}</b><br><small class="muted">{{ $device->mqtt_key }}</small></td>
                            <td><span class="badge {{ $online ? 'green' : 'gray' }}">{{ $online ? 'Online' : 'Offline' }}</span></td>
                            <td>{{ $device->last_seen_at?->timezone(config('app.timezone'))->diffForHumans() ?? '—' }}</td>
                            <td>{{ $state?->temperature_c !== null ? number_format($state->temperature_c, 1).' °C' : '—' }}</td>
                            <td>{{ $state?->humidity_pct !== null ? number_format($state->humidity_pct, 1).'%' : '—' }}</td>
                            <td>{{ $state?->gas_adc ?? '—' }}</td>
                            <td>
                                <div class="fan-control-inline" data-fan-container data-device-id="{{ $device->id }}">
                                    <span class="badge {{ $fan === 'on' ? 'green' : 'gray' }}" data-fan-badge data-device-id="{{ $device->id }}">{{ strtoupper($fan) }}</span>
                                    <form data-fan-form action="{{ route('devices.fan', $device) }}" method="post" data-device-id="{{ $device->id }}" style="display:inline-block; margin-left: 0.35rem;">
                                        @csrf
                                        <input type="hidden" name="state" value="{{ $fan === 'on' ? 'off' : 'on' }}" data-fan-target-input>
                                        <button class="button secondary small-button" type="submit" @disabled(!$online) data-fan-btn>
                                            {{ $fan === 'on' ? 'Matikan' : 'Nyalakan' }}
                                        </button>
                                    </form>
                                </div>
                            </td>
                            <td>{{ $state?->rssi_dbm !== null ? $state->rssi_dbm.' dBm' : '—' }}</td>
                            <td>{{ $state?->uptime_s !== null ? gmdate('H:i:s', (int) $state->uptime_s) : '—' }}</td>
                            <td>{{ $device->firmware_version ?? '—' }}</td>
                            <td><a class="button secondary small-button" href="{{ route('sensors.index', ['device' => $device->id]) }}">Log Sensor</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif

    @if($cameras->isNotEmpty())
    <section class="card table-card section-gap">
        <div class="panel-head">
            <div><h2>Node Kamera <span class="badge yellow">ESP32-CAM</span></h2></div>
        </div>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Perangkat</th>
                        <th>Status</th>
                        <th>Terakhir aktif</th>
                        <th>Firmware</th>
                        <th>Total Deteksi</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($cameras as $device)
                        @php($online = $device->last_seen_at?->gte(now()->subSeconds(20)))
                        <tr>
                            <td><b>{{ $device->name }}</b><br><small class="muted">{{ $device->mqtt_key }}</small></td>
                            <td><span class="badge {{ $online ? 'green' : 'gray' }}">{{ $online ? 'Online' : 'Offline' }}</span></td>
                            <td>{{ $device->last_seen_at?->timezone(config('app.timezone'))->diffForHumans() ?? '—' }}</td>
                            <td>{{ $device->firmware_version ?? '—' }}</td>
                            <td>{{ $device->detections_count ?? 0 }}</td>
                            <td>
                                <form data-capture-form action="{{ route('devices.capture', $device) }}" method="post">
                                    @csrf
                                    <button class="button primary small-button" type="submit" @disabled(!$online)>Minta Capture</button>
                                    <span class="muted" data-capture-status></span>
                                </form>
                                <form action="{{ route('devices.rotate-token', $device) }}" method="post" class="section-gap" data-rotate-token-form>
                                    @csrf
                                    <button class="button secondary small-button" type="submit" data-rotate-token-button>Buat Ulang Token</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    @endif
@endif

<p class="muted section-gap">Log sensor dicatat setiap {{ $interval }} detik — atur di Pengaturan.</p>
@endsection
