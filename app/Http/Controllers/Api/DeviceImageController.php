<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDeviceImageRequest;
use App\Jobs\ProcessBananaDetection;
use App\Models\CaptureRequest;
use App\Models\Detection;
use App\Models\Device;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;

class DeviceImageController extends Controller
{
    public function __invoke(StoreDeviceImageRequest $request): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('authenticated_device');
        $data = $request->validated();
        $capture = null;
        if (isset($data['request_id'])) {
            $capture = CaptureRequest::find($data['request_id']);
            if (! $capture || $capture->device_id !== $device->id || $capture->expires_at->isPast()) {
                return response()->json(['error' => ['code' => 'capture_request_mismatch', 'message' => 'Request capture tidak cocok dengan perangkat.']], 422);
            }
            $existing = Detection::where('capture_request_id', $capture->id)->first();
            if ($existing) { return response()->json(['detection_id' => $existing->id, 'status' => $existing->status], 202); }
        }

        $path = $request->file('image')->store('detections/originals', 'local');
        try {
            $detection = Detection::create([
                'device_id' => $device->id,
                'user_id' => $device->user_id,
                'capture_request_id' => $capture?->id,
                'source' => $data['source'],
                'status' => 'queued',
                'original_path' => $path,
                'sensor_snapshot' => $this->sensorSnapshot($data),
            ]);
        } catch (QueryException $exception) {
            if (! $capture) { throw $exception; }
            Storage::disk('local')->delete($path);
            $detection = Detection::where('capture_request_id', $capture->id)->firstOrFail();

            return response()->json(['detection_id' => $detection->id, 'status' => $detection->status], 202);
        }

        $capture?->update(['status' => 'uploaded', 'uploaded_at' => now(), 'expires_at' => now()->addMinutes(15)]);
        $device->update(['last_seen_at' => now()]);
        ProcessBananaDetection::dispatch($detection->id);

        return response()->json(['detection_id' => $detection->id, 'status' => 'queued'], 202);
    }

    /** @param array<string, mixed> $data @return array<string, float|int|string>|null */
    private function sensorSnapshot(array $data): ?array
    {
        $snapshot = array_filter([
            'temperature_c' => isset($data['temperature_c']) ? (float) $data['temperature_c'] : null,
            'humidity_pct' => isset($data['humidity_pct']) ? (float) $data['humidity_pct'] : null,
            'gas_adc' => $data['gas_adc'] ?? null,
        ], fn ($value): bool => $value !== null);

        return $snapshot ? [...$snapshot, 'source' => 'device_upload'] : null;
    }
}
