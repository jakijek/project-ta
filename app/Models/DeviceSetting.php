<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceSetting extends Model
{
    protected $table = 'device_settings';

    public $incrementing = false;

    protected $primaryKey = 'device_id';

    protected $keyType = 'string';

    protected $fillable = [
        'device_id',
        'gas_trigger_threshold',
        'gas_reset_threshold',
        'trigger_duration_sec',
        'capture_cooldown_sec',
        'telemetry_interval_sec',
        'camera_resolution',
        'jpeg_quality',
        'desired_version',
        'applied_version',
        'sync_status',
    ];

    protected function casts(): array
    {
        return [
            'gas_trigger_threshold' => 'integer',
            'gas_reset_threshold' => 'integer',
            'trigger_duration_sec' => 'integer',
            'capture_cooldown_sec' => 'integer',
            'telemetry_interval_sec' => 'integer',
            'jpeg_quality' => 'integer',
            'desired_version' => 'integer',
            'applied_version' => 'integer',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}