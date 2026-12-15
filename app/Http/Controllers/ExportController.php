<?php

namespace App\Http\Controllers;

use App\Models\Detection;
use App\Models\DeviceEvent;
use App\Models\SensorReading;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Export riwayat ke CSV (kompatibel Excel: UTF-8 BOM + CRLF).
 */
class ExportController extends Controller
{
    public function sensorLogs(): StreamedResponse
    {
        return $this->csv('sensor-logs-'.now()->format('Ymd-His'), [
            ['Waktu', 'Perangkat', 'MQTT Key', 'Suhu (C)', 'Kelembapan (%)', 'Gas (ADC)', 'RSSI (dBm)'],
            SensorReading::query()
                            ->whereHas('device', fn ($q) => $q->where('user_id', auth()->id()))
                            ->with('device:id,name,mqtt_key,user_id')
                ->orderByDesc('recorded_at')
                ->chunkMap(fn ($r) => [
                    $r->recorded_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                    $r->device?->name ?? '',
                    $r->device?->mqtt_key ?? '',
                    number_format($r->temperature_c, 2, '.', ''),
                    number_format($r->humidity_pct, 2, '.', ''),
                    $r->gas_adc,
                    $r->rssi_dbm,
                ], 500),
        ]);
    }

    public function detections(): StreamedResponse
    {
        return $this->csv('detections-'.now()->format('Ymd-His'), [
            ['Waktu', 'Sumber', 'Kondisi Dominan', 'Confidence', 'Jumlah Objek', 'Status', 'Perangkat'],
            Detection::query()
                            ->where('user_id', auth()->id())
                            ->with('device:id,name')
                ->orderByDesc('created_at')
                ->chunkMap(function ($d) {
                    $classes = $d->objects->isEmpty() ? '' : $d->objects
                        ->map(fn ($o) => $o->class_name.' ('.number_format(($o->confidence ?? 0) * 100, 1).'%)')
                        ->implode('; ');
                    $raw = $d->objects->map(fn ($o) => $o->class_name)->unique()->implode('; ');
                    return [
                        $d->created_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                        $d->source,
                        $d->dominant_class ?? 'unknown',
                        $d->dominant_confidence !== null ? number_format($d->dominant_confidence * 100, 2, '.', '').'%' : '',
                        $d->object_count,
                        $d->status,
                        $raw,
                    ];
                }, 500),
        ]);
    }

    public function anomalies(): StreamedResponse
    {
        return $this->csv('anomali-threshold-'.now()->format('Ymd-His'), [
            ['Waktu', 'Perangkat', 'MQTT Key', 'Tipe Event', 'Severity', 'Event ID', 'Detail'],
            DeviceEvent::query()
                            ->whereHas('device', fn ($q) => $q->where('user_id', auth()->id()))
                            ->with('device:id,name,mqtt_key,user_id')
                ->orderByDesc('occurred_at')
                ->chunkMap(function ($e) {
                    $payload = $e->payload ?? [];
                    $detail = collect([
                        $payload['message'] ?? null,
                        ...array_map(
                            fn ($k, $v) => $k.': '.$v,
                            array_keys(collect($payload)->except(['message'])->all()),
                            array_values(collect($payload)->except(['message'])->all()),
                        ),
                    ])->filter()->implode(' | ');
                    return [
                        $e->occurred_at->timezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                        $e->device?->name ?? '',
                        $e->device?->mqtt_key ?? '',
                        $e->event_type,
                        $e->severity,
                        $e->event_id,
                        $detail,
                    ];
                }, 500),
        ]);
    }

    private function csv(string $filename, array $columns): StreamedResponse
    {
        [$header, $rows] = $columns;

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM agar Excel baca UTF-8
            fputcsv($out, $header, ',', '"', '\\', "\r\n");
            foreach ($rows as $row) {
                fputcsv($out, $row, ',', '"', '\\', "\r\n");
            }
            fclose($out);
        }, $filename.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
