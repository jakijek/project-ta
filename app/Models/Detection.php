<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Detection extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = ['device_id', 'capture_request_id', 'user_id', 'source', 'status', 'original_path', 'annotated_path', 'dominant_class', 'dominant_confidence', 'object_count', 'model_name', 'model_version', 'inference_ms', 'sensor_snapshot', 'error_message'];

    protected function casts(): array
    {
        return ['sensor_snapshot' => 'array', 'dominant_confidence' => 'float', 'inference_ms' => 'float'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function captureRequest(): BelongsTo
    {
        return $this->belongsTo(CaptureRequest::class);
    }

    public function objects(): HasMany
    {
        return $this->hasMany(DetectionObject::class);
    }
}
