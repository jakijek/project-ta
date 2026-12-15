<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Services\MqttPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class DeviceFanController extends Controller
{
    public function __invoke(Request $request, Device $device, MqttPublisher $publisher): JsonResponse
    {
        abort_unless($device->user_id === $request->user()->id, 403);

        if ($device->device_type === 'camera') {
            return response()->json(['error' => ['code' => 'invalid_device_type', 'message' => 'Relay kipas terhubung pada node sensor di pin D19, bukan kamera.']], 422);
        }

        if (! $device->last_seen_at || $device->last_seen_at->lt(now()->subSeconds(60))) {
            return response()->json(['error' => ['code' => 'device_offline', 'message' => 'Node sensor sedang offline.']], 409);
        }

        $validated = $request->validate([
            'state' => ['required', Rule::in(['on', 'off', 'toggle'])],
        ]);

        $currentState = $device->latestState?->raw_payload['fan_state']
            ?? Cache::get("device:{$device->id}:fan_state", 'off');

        $targetState = match ($validated['state']) {
            'on' => 'on',
            'off' => 'off',
            'toggle' => ($currentState === 'on') ? 'off' : 'on',
        };

        $commandId = (string) Str::uuid();
        $payload = [
            'action' => 'fan',
            'command_id' => $commandId,
            'state' => $targetState,
            'source' => 'manual',
            'requested_at' => now()->toIso8601String(),
        ];

        try {
            $baseTopic = trim((string) config('services.mqtt.base_topic', 'banana'), '/');
            $publisher->publish("{$baseTopic}/{$device->mqtt_key}/command", $payload);
        } catch (Throwable $exception) {
            Log::error('Fan command publish failed.', [
                'device_id' => $device->id,
                'error_type' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['error' => ['code' => 'mqtt_unavailable', 'message' => 'Gagal mengirim perintah ke broker MQTT: '.$exception->getMessage()]], 503);
        }

        Cache::put("device:{$device->id}:fan_state", $targetState, now()->addMinutes(10));
        if ($device->latestState) {
            $rawPayload = $device->latestState->raw_payload ?? [];
            $rawPayload['fan_state'] = $targetState;
            $device->latestState->update(['raw_payload' => $rawPayload]);
        } else {
            $device->latestState()->create([
                'received_at' => now(),
                'raw_payload' => ['fan_state' => $targetState],
            ]);
        }

        return response()->json([
            'status' => 'command_sent',
            'fan_state' => $targetState,
            'device_id' => $device->id,
            'message' => 'Perintah kipas ('.strtoupper($targetState).') berhasil dikirim.',
        ], 200);
    }
}
