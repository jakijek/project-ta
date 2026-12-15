<?php

namespace App\Http\Controllers;

use App\Models\SensorReading;
use App\Services\RuntimeSettings;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DeviceController extends Controller
{
    public function index(): View
    {
        $devices = $this->userDeviceQuery()->with('latestState')->withCount('detections')
            ->orderByRaw("CASE device_type WHEN 'sensor' THEN 0 WHEN 'camera' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get();

        return view('devices.index', [
            'devices' => $devices,
            'interval' => $this->logInterval(),
        ]);
    }

    public function sensorLogs(Request $request, RuntimeSettings $settings): View
    {
        $filters = $request->validate([
            'device' => ['nullable', 'uuid', 'exists:devices,id'],
            'range' => ['nullable', 'in:1h,6h,24h,7d,30d,all'],
        ]);
        $range = $filters['range'] ?? '24h';

        $readings = SensorReading::query()
            ->with('device:id,name,mqtt_key')
                    ->whereHas('device', fn ($query) => $query->where('user_id', auth()->id()))
                    ->when($filters['device'] ?? null, fn ($query, $deviceId) => $query->where('device_id', $deviceId))
                    ->when($range !== 'all', fn ($query) => $query->where('recorded_at', '>=', now()->sub(match ($range) {
                        '1h' => '1 hour',
                        '6h' => '6 hours',
                        '24h' => '24 hours',
                        '7d' => '7 days',
                        '30d' => '30 days',
                    })))
                    ->orderByDesc('recorded_at')
                    ->paginate(25)
                    ->withQueryString();

                return view('sensors.index', [
                    'readings' => $readings,
                            'devices' => $this->userDeviceQuery()->where('device_type', 'sensor')->orderBy('name')->get(['id', 'name', 'mqtt_key']),
                    'filters' => ['device' => $filters['device'] ?? '', 'range' => $range],
                    'interval' => $this->logInterval(),
                ]);
            }

    private function logInterval(): int
    {
        $stored = (int) app(RuntimeSettings::class)->get('sensor_log_interval_sec');

        return max(1, $stored ?: 60);
    }
}
