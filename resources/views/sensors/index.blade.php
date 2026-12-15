@extends('layouts.app')

@section('title', 'Log Sensor · BananaSense')
@section('page-title', 'Log Data Sensor')

@section('content')
<div class="page-head">
    <div>
        <h1>Log Data Sensor</h1>
        <p>Riwayat pencatatan telemetry per interval {{ $interval }} detik. Dashboard dan trigger tetap memakai data realtime, bukan log ini.</p>
    </div>
    <a class="button secondary" href="{{ route('sensors.export', array_filter(['device' => $filters['device'] ?? '', 'range' => $filters['range'] ?? '24h'], fn($v) => $v !== '')) }}">⤓ Export CSV</a>
</div>

<form class="toolbar" method="get">
    <select class="select" name="device">
        <option value="">Semua perangkat</option>
        @foreach($devices as $device)
            <option value="{{ $device->id }}" @selected(($filters['device'] ?? '') === $device->id)>{{ $device->name }} ({{ $device->mqtt_key }})</option>
        @endforeach
    </select>
    <select class="select" name="range">
        @foreach(['1h' => '1 jam terakhir', '6h' => '6 jam terakhir', '24h' => '24 jam terakhir', '7d' => '7 hari terakhir', '30d' => '30 hari terakhir', 'all' => 'Semua waktu'] as $value => $label)
            <option value="{{ $value }}" @selected(($filters['range'] ?? '24h') === $value)>{{ $label }}</option>
        @endforeach
    </select>
    <button class="button secondary" type="submit">Filter</button>
</form>

<div class="card table-card">
    @if($readings->isEmpty())
        <div class="empty">
            <div class="empty-icon"><img src="{{ asset('images/empty-state.png') }}" alt=""></div>
            <h2>Belum ada data</h2>
            <p>Log akan terisi setelah perangkat mengirim telemetry melewati interval pencatatan.</p>
        </div>
    @else
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Perangkat</th>
                        <th>Suhu</th>
                        <th>Kelembapan</th>
                        <th>Gas</th>
                        <th>RSSI</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($readings as $reading)
                        <tr>
                            <td>{{ $reading->recorded_at->timezone(config('app.timezone'))->format('d M Y, H:i:s') }}</td>
                            <td>{{ $reading->device?->name ?? '—' }}</td>
                            <td>{{ number_format($reading->temperature_c, 1) }} °C</td>
                            <td>{{ number_format($reading->humidity_pct, 1) }}%</td>
                            <td>{{ $reading->gas_adc }}</td>
                            <td>{{ $reading->rssi_dbm }} dBm</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="pagination">{{ $readings->links() }}</div>
    @endif
</div>
@endsection
