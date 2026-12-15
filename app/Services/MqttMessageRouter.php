<?php

namespace App\Services;

use App\Jobs\SendTelegramNotification;
use App\Models\CaptureRequest;
use App\Models\Device;
use App\Models\DeviceEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use JsonException;

class MqttMessageRouter
{
    public function __construct(private readonly DeviceTelemetryService $telemetry) {}

    /** @throws JsonException|ValidationException */
    public function handle(string $topic, string $message, ?CarbonImmutable $receivedAt = null): void
    {
        $baseTopic = preg_quote((string) config('services.mqtt.base_topic', 'banana'), '#');
        if (! preg_match("#^{$baseTopic}/([^/]+)/(telemetry|status|event)$#", $topic, $matches)) {
            throw ValidationException::withMessages(['topic' => 'Unexpected MQTT topic.']);
        }

        $payload = json_decode($message, true, 32, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw ValidationException::withMessages(['payload' => 'MQTT payload must be a JSON object.']);
        }

        $device = Device::query()->where('mqtt_key', $matches[1])->first();
        if (! $device) {
            throw ValidationException::withMessages(['device' => 'Unrecognized MQTT device.']);
        }

        $receivedAt ??= CarbonImmutable::now();
        match ($matches[2]) {
            'telemetry' => $this->telemetry->ingest($device, $payload, $receivedAt),
            'status' => $this->handleStatus($device, $payload, $receivedAt),
            'event' => $this->handleEvent($device, $payload, $receivedAt),
        };
    }

    private function handleStatus(Device $device, array $payload, CarbonImmutable $receivedAt): void
    {
        $data = Validator::make($payload, [
            'device_id' => ['required', Rule::in([$device->mqtt_key])],
            'status' => ['required', Rule::in(['online', 'offline'])],
            'firmware_version' => ['nullable', 'string', 'max:100'],
            'boot_id' => ['nullable', 'string', 'max:100'],
            'simulation' => ['sometimes', 'boolean'],
        ])->validate();

        $updates = ['firmware_version' => $data['firmware_version'] ?? $device->firmware_version];
        if ($data['status'] === 'online') {
            $updates['last_seen_at'] = $receivedAt;
        }
        $device->forceFill($updates)->save();
    }

    private function handleEvent(Device $device, array $payload, CarbonImmutable $receivedAt): void
    {
        $data = Validator::make($payload, [
            'device_id' => ['required', Rule::in([$device->mqtt_key])],
            'event_id' => ['required', 'string', 'max:100'],
            'event_type' => ['required', Rule::in(['capture_started', 'capture_failed', 'threshold_exceeded', 'config_applied', 'upload_failed', 'fan_state_changed'])],
            'severity' => ['sometimes', Rule::in(['info', 'warning', 'error'])],
            'fan_state' => ['sometimes', Rule::in(['on', 'off'])],
            'source' => ['sometimes', 'string', 'max:50'],
            'request_id' => ['sometimes', 'uuid'],
            'version' => ['sometimes', 'integer', 'min:1'],
            'gas_adc' => ['sometimes', 'integer', 'between:0,65535'],
            'occurred_at' => ['sometimes', 'date'],
            'message' => ['sometimes', 'string', 'max:1000'],
            'simulation' => ['sometimes', 'boolean'],
        ])->validate();

        DB::transaction(function () use ($device, $data, $receivedAt): void {
            $event = DeviceEvent::query()->firstOrCreate(
                ['device_id' => $device->id, 'event_id' => $data['event_id']],
                [
                    'event_type' => $data['event_type'],
                    'severity' => $data['severity'] ?? 'info',
                    'payload' => $data,
                    'occurred_at' => isset($data['occurred_at']) ? CarbonImmutable::parse($data['occurred_at']) : $receivedAt,
                    'received_at' => $receivedAt,
                ],
            );

            if (! $event->wasRecentlyCreated) {
                return;
            }

            if (isset($data['request_id'])) {
                $capture = CaptureRequest::query()->whereKey($data['request_id'])->whereBelongsTo($device)->first();
                if ($capture && $data['event_type'] === 'capture_started') {
                    $capture->update(['status' => 'acknowledged', 'acknowledged_at' => $receivedAt]);
                } elseif ($capture && in_array($data['event_type'], ['capture_failed', 'upload_failed'], true)) {
                    $capture->update(['status' => 'failed', 'error_message' => $data['message'] ?? 'Device reported a capture failure.']);
                }
            }

            if ($data['event_type'] === 'config_applied' && isset($data['version'])) {
                DB::table('device_settings')->where('device_id', $device->id)->where('desired_version', $data['version'])->update([
                    'applied_version' => $data['version'],
                    'sync_status' => 'applied',
                    'updated_at' => $receivedAt,
                ]);
            }

            if ($data['event_type'] === 'fan_state_changed' && isset($data['fan_state'])) {
                \Illuminate\Support\Facades\Cache::put("device:{$device->id}:fan_state", $data['fan_state'], now()->addMinutes(10));
                if ($device->latestState) {
                    $raw = $device->latestState->raw_payload ?? [];
                    $raw['fan_state'] = $data['fan_state'];
                    $device->latestState->update(['raw_payload' => $raw]);
                }
            }

            if ($data['event_type'] === 'threshold_exceeded') {
                SendTelegramNotification::dispatch(
                    'threshold_exceeded',
                    DeviceEvent::class,
                    (string) $event->id,
                    "device_event:{$event->id}:telegram",
                    "BananaSense: ambang gas terlampaui pada perangkat {$device->name}.",
                );
            }
        });
    }
}
