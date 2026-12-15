<?php

namespace App\Events;

use App\Models\Detection;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class DetectionUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Detection $detection) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        // ponytail: dashboard-wide for now; scope per-user when multi-tenant.
        return [new PrivateChannel('dashboard')];
    }

    public function broadcastAs(): string
    {
        return 'detection.updated';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->detection->id,
            'status' => $this->detection->status,
            'capture_request_id' => $this->detection->capture_request_id,
            'dominant_class' => $this->detection->dominant_class,
            'dominant_confidence' => $this->detection->dominant_confidence,
            'object_count' => $this->detection->object_count,
        ];
    }
}
