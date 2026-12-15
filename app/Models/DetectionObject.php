<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DetectionObject extends Model
{
    protected $fillable = ['class_id', 'class_name', 'confidence', 'x1', 'y1', 'x2', 'y2'];
}
