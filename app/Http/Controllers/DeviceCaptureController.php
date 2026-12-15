<?php

namespace App\Http\Controllers;

use App\Models\CaptureRequest;
use App\Models\Device;
use App\Services\MqttPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class DeviceCaptureController extends Controller
{
    public function __invoke(Request $request, Device $device, MqttPublisher $publisher): JsonResponse
    {
        abort_unless($device->user_id === $request->user()->id, 403);

        if ($device->device_type === 'sensor') {
            return response()->json(['error' => ['code' => 'not_a_camera', 'message' => 'Perangkat ini node sensor, bukan kamera. Pilih perangkat kamera.']], 422);
        }

        if (! $device->last_seen_at || $device->last_seen_at->lt(now()->subSeconds(20))) {
            return response()->json(['error' => ['code' => 'device_offline', 'message' => 'Perangkat sedang offline.']], 409);
        }

        CaptureRequest::expireStaleFor($device);

        $busy = $device->captureRequests()
            ->whereIn('status', CaptureRequest::ACTIVE_STATUSES)
            ->where('expires_at', '>', now())
            ->exists();
        if ($busy) {
            return response()->json(['error' => ['code' => 'device_busy', 'message' => 'Perangkat sedang memproses permintaan capture lain.']], 409);
        }

        $capture = CaptureRequest::query()->create([
            'device_id' => $device->id,
            'user_id' => $request->user()->id,
            'source' => 'manual',
            'status' => 'requested',
            'requested_at' => now(),
            'expires_at' => now()->addMinutes(2),
        ]);

        $payload = [
            'action' => 'capture',
            'request_id' => $capture->id,
            'source' => 'manual',
            'requested_at' => $capture->requested_at->toIso8601String(),
        ];

        try {
            $publisher->publish(trim((string) config('services.mqtt.base_topic'), '/')."/{$device->mqtt_key}/command", $payload);
        } catch (Throwable $exception) {
            $capture->update(['status' => 'failed', 'error_message' => 'MQTT publish failed: '.$exception->getMessage()]);
            Log::error('Capture command publish failed.', ['request_id' => $capture->id, 'device_id' => $device->id, 'error_type' => $exception::class]);

            return response()->json(['error' => ['code' => 'mqtt_unavailable', 'message' => 'Perintah capture tidak dapat dikirim.']], 503);
        }

        return response()->json(['request_id' => $capture->id, 'status' => $capture->status], 202);
    }
}
