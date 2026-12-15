<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CaptureRequest extends Model
{
    use HasUuids;

    public const ACTIVE_STATUSES = ['requested', 'acknowledged', 'uploaded', 'processing'];

    protected $fillable = ['device_id', 'user_id', 'source', 'status', 'requested_at', 'expires_at', 'acknowledged_at', 'uploaded_at', 'completed_at', 'error_message'];

    protected function casts(): array
    {
        return ['requested_at' => 'datetime', 'expires_at' => 'datetime', 'acknowledged_at' => 'datetime', 'uploaded_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Tutup permintaan yang macet: belum direspons perangkat setelah kedaluwarsa,
     * atau terjebak di tahap upload/processing terlalu lama (job hilang dari queue).
     */
    public static function expireStaleFor(Device $device): int
    {
        $expired = $device->captureRequests()
            ->whereIn('status', ['requested', 'acknowledged'])
            ->where('expires_at', '<=', now())
            ->update(['status' => 'failed', 'error_message' => 'Kedaluwarsa — perangkat tidak merespons.']);

        $stalled = $device->captureRequests()
            ->whereIn('status', ['uploaded', 'processing'])
            ->where('requested_at', '<=', now()->subMinutes(15))
            ->update(['status' => 'failed', 'error_message' => 'Pipeline deteksi tidak selesai — permintaan ditutup otomatis.']);

        return $expired + $stalled;
    }
}
