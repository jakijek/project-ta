<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\DeviceReadingsRequest;
use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

class DeviceTelemetryController extends Controller
{
    public function latest(Device $device): JsonResponse
    {
        abort_unless($device->user_id === auth()->id(), 403);
        $device->load('latestState');

        return response()->json([
            'device' => [
                'id' => $device->id,
                'mqtt_key' => $device->mqtt_key,
                'name' => $device->name,
                'firmware_version' => $device->firmware_version,
                'online' => $device->last_seen_at?->gte(now()->subSeconds(20)) ?? false,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            ],
            'telemetry' => $device->latestState ? [
                'temperature_c' => $device->latestState->temperature_c,
                'humidity_pct' => $device->latestState->humidity_pct,
                'gas_adc' => $device->latestState->gas_adc,
                'fan_state' => $device->latestState->raw_payload['fan_state'] ?? \Illuminate\Support\Facades\Cache::get("device:{$device->id}:fan_state", 'off'),
                'rssi_dbm' => $device->latestState->rssi_dbm,
                'uptime_s' => $device->latestState->uptime_s,
                'boot_id' => $device->latestState->boot_id,
                'sequence' => $device->latestState->sequence,
                'received_at' => $device->latestState->received_at->toIso8601String(),
            ] : null,
        ]);
    }

    public function readings(DeviceReadingsRequest $request, Device $device): JsonResponse
    {
        abort_unless($device->user_id === auth()->id(), 403);
        $range = $request->validated('range', '1h');
        $since = CarbonImmutable::now()->sub(match ($range) {
            '1h' => '1 hour',
            '6h' => '6 hours',
            '24h' => '24 hours',
            '7d' => '7 days',
        });
        $readings = $device->sensorReadings()
            ->where('recorded_at', '>=', $since)
            ->orderBy('recorded_at')
            ->get(['temperature_c', 'humidity_pct', 'gas_adc', 'rssi_dbm', 'recorded_at']);

        return response()->json(['device_id' => $device->id, 'range' => $range, 'readings' => $readings]);
    }
}
