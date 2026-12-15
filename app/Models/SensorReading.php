<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SensorReading extends Model
{
    public $timestamps = false;

    protected $fillable = ['device_id', 'temperature_c', 'humidity_pct', 'gas_adc', 'rssi_dbm', 'recorded_at'];

    protected function casts(): array
    {
        return ['temperature_c' => 'float', 'humidity_pct' => 'float', 'gas_adc' => 'integer', 'rssi_dbm' => 'integer', 'recorded_at' => 'immutable_datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
