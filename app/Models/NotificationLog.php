<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationLog extends Model
{
    protected $fillable = ['event_type', 'reference_type', 'reference_id', 'channel', 'dedup_key', 'status', 'sent_at', 'error_message'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];
    }
}
