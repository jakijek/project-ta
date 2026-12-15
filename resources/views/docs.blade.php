@extends('layouts.app')

@section('title', 'Dokumentasi · BananaSense')
@section('page-title', 'Dokumentasi')

@section('content')
<div class="page-head">
    <div>
        <h1>Dokumentasi</h1>
        <p>Panduan menghubungkan node sensor dan node kamera ke BananaSense.</p>
    </div>
</div>

<div class="stack">
    <section class="card panel">
        <div class="panel-head">
            <div><h2>Kredensial MQTT</h2><small>Dipakai semua perangkat — isi di portal konfigurasi firmware.</small></div>
            <span class="badge {{ $mqtt['tls'] ? 'green' : 'gray' }}">{{ $mqtt['tls'] ? 'TLS aktif' : 'Tanpa TLS' }}</span>
        </div>
        <ul class="device-credentials">
            <li><span>Host</span><code>{{ $mqtt['host'] ?: '—' }}</code></li>
            <li><span>Port</span><code>{{ $mqtt['port'] ?: '—' }}</code></li>
            <li><span>Username</span><code>{{ $mqtt['username'] ?: '—' }}</code></li>
            <li><span>Password</span><span>{{ $mqtt['password_set'] ? 'Sudah diatur — lihat halaman Pengaturan' : 'Belum diatur — atur di halaman Pengaturan' }}</span></li>
            <li><span>Base topic</span><code>{{ $mqtt['base_topic'] }}</code></li>
        </ul>
        <form class="mqtt-test" data-mqtt-test-form method="POST" action="{{ route('docs.mqtt-test') }}">
            @csrf
            <button type="submit" class="button secondary small-button">Test Koneksi</button>
            <span data-mqtt-test-status role="status" aria-live="polite"></span>
        </form>
    </section>

    <section class="card panel">
        <div class="panel-head">
            <div><h2>Device ID</h2><small>Unik per perangkat — dipakai sebagai MQTT client ID dan bagian topic.</small></div>
        </div>
        @if($devices->isEmpty())
        <div class="empty">
            <h3>Belum ada perangkat</h3>
            <p>Perangkat dibuat otomatis saat pendaftaran akun.</p>
        </div>
        @else
        <ul class="device-credentials">
            @foreach($devices as $device)
            <li>
                <span>{{ $device->name }}</span>
                <code>{{ $device->mqtt_key }}</code>
                <button type="button" class="button secondary small-button copy-btn" data-copy="{{ $device->mqtt_key }}">Copy</button>
            </li>
            @endforeach
        </ul>
        <p class="muted section-gap">Struktur topic: <code>{{ $mqtt['base_topic'] }}/&lt;device_id&gt;/…</code></p>
        @endif
    </section>

    <section class="card panel">
        <div class="panel-head">
            <div><h2>Device Token</h2><small>Hanya untuk node kamera.</small></div>
            <span class="badge yellow">Hanya node kamera</span>
        </div>
        <div class="stack">
            <p>Node sensor <b>tidak perlu token</b> — cukup MQTT dan Device ID.</p>
            <p>Node kamera memakai token sebagai header <code>Authorization: Bearer &lt;token&gt;</code> saat mengirim citra ke server. Token hanya ditampilkan sekali saat dibuat; jika hilang, buat ulang lewat tombol <b>Buat Ulang Token</b> di halaman Perangkat.</p>
            <a class="button secondary" href="{{ route('devices.index') }}">Buka halaman Perangkat</a>
        </div>
    </section>

    <section class="card panel">
        <div class="panel-head">
            <div><h2>Langkah Menghubungkan</h2><small>Flash firmware, buka portal, isi kredensial.</small></div>
        </div>
        <ol class="doc-steps">
            <li>
                <b>Flash firmware</b>
                <p>Node sensor: <code>esp32-dev/BananaSenseNode</code> (board ESP32 Dev Module). Node kamera: <code>esp32-cam/BananaSenseCam</code> (board AI-Thinker ESP32-CAM). Detail lengkap ada di <code>firmware/README.md</code>.</p>
            </li>
            <li>
                <b>Buka portal konfigurasi</b>
                <p>Hubungkan HP/laptop ke WiFi <code>BananaSense-Node-Setup</code> atau <code>BananaSense-Cam-Setup</code> (password <code>bananasense</code>), lalu buka <code>192.168.4.1</code>. Untuk membuka portal lagi nanti: tahan tombol BOOT sambil tekan reset.</p>
            </li>
            <li>
                <b>Isi form kredensial</b>
                <p>WiFi rumah, kredensial MQTT di atas, Device ID perangkat, dan Laravel URL <code>{{ rtrim(config('app.url'), '/') }}</code>. Khusus node kamera, isi juga Device Token.</p>
            </li>
            <li>
                <b>Simpan dan restart</b>
                <p>Klik Save — perangkat restart dan langsung terhubung. Status perangkat bisa dipantau di halaman Perangkat.</p>
            </li>
        </ol>
    </section>

    <section class="card panel">
        <div class="panel-head">
            <div><h2>Wiring Hardware Node Sensor</h2><small>Pinout sensor dan relay kipas di ESP32 Dev Module.</small></div>
            <span class="badge blue">ESP32 Dev Module</span>
        </div>
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Komponen</th>
                        <th>Pin ESP32</th>
                        <th>Keterangan</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td><b>Sensor DHT22 (Data)</b></td>
                        <td><code>D4</code> (GPIO 4)</td>
                        <td>Suhu dan kelembapan ruang</td>
                    </tr>
                    <tr>
                        <td><b>Sensor Gas MQ (AOUT)</b></td>
                        <td><code>D34</code> (GPIO 34)</td>
                        <td>ADC1 analog input gas etilen / VOC</td>
                    </tr>
                    <tr>
                        <td><b>Relay Kipas 1-Channel (IN)</b></td>
                        <td><code>D19</code> (GPIO 19)</td>
                        <td>Kontrol kipas sirkulasi (logika <b>Active LOW</b>: output LOW = ON, HIGH = OFF)</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="muted section-gap">Koneksi relay: Sambungkan <b>VCC</b> ke 5V/VIN, <b>GND</b> ke GND, dan <b>IN</b> ke pin D19. Beban daya kipas dipasang seri pada terminal <b>COM</b> dan <b>NO</b>.</p>
    </section>
</div>
@endsection
