<?php

use App\Http\Controllers\Api\DeviceImageController;
use Illuminate\Support\Facades\Route;

Route::post('/device/v1/images', DeviceImageController::class)
    ->middleware(['throttle:20,1', 'device.auth'])
    ->name('device.images.store');
