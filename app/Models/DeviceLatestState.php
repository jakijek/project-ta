<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeviceLatestState extends Model
{
    public $timestamps = false;

    protected $primaryKey = 'device_id';

    public $incrementing = false;

    protected $fillable = ['device_id', 'temperature_c', 'humidity_pct', 'gas_adc', 'rssi_dbm', 'uptime_s', 'boot_id', 'sequence', 'received_at', 'raw_payload'];

    protected function casts(): array
    {
        return ['temperature_c' => 'float', 'humidity_pct' => 'float', 'gas_adc' => 'integer', 'rssi_dbm' => 'integer', 'uptime_s' => 'integer', 'sequence' => 'integer', 'received_at' => 'immutable_datetime', 'raw_payload' => 'array'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
