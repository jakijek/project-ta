<?php

use App\Http\Controllers\Api\DeviceTelemetryController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DetectionController;
use App\Http\Controllers\DetectionImageController;
use App\Http\Controllers\DetectionUploadController;
use App\Http\Controllers\DeviceCaptureController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\DeviceFanController;
use App\Http\Controllers\DeviceTokenController;
use App\Http\Controllers\DocsController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\MqttConnectionTestController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'landing')->name('landing');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthController::class, 'loginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1')->name('login.store');
    Route::get('/register', [AuthController::class, 'registerForm'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1')->name('register.store');
});
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');
Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/devices', [DeviceController::class, 'index'])->name('devices.index');
    Route::get('/sensor-logs', [DeviceController::class, 'sensorLogs'])->name('sensors.index');
    Route::get('/sensor-logs/export', [ExportController::class, 'sensorLogs'])->name('sensors.export');
    Route::get('/detections/export', [ExportController::class, 'detections'])->name('detections.export');
    Route::get('/anomalies/export', [ExportController::class, 'anomalies'])->name('anomalies.export');
    Route::get('/detections', [DetectionController::class, 'index'])->name('detections.index');
    Route::get('/detections/{detection}', [DetectionController::class, 'show'])->name('detections.show');
    Route::get('/detections/{detection}/image/{variant}', DetectionImageController::class)->name('detections.image');
    Route::post('/detections/upload', DetectionUploadController::class)->middleware('throttle:10,1')->name('detections.upload');
    Route::post('/devices/{device}/capture', DeviceCaptureController::class)->middleware('throttle:6,1')->name('devices.capture');
    Route::post('/devices/{device}/fan', DeviceFanController::class)->middleware('throttle:12,1')->name('devices.fan');
    Route::post('/devices/{device}/rotate-token', DeviceTokenController::class)->middleware('throttle:6,1')->name('devices.rotate-token');
    Route::get('/api/devices/{device}/latest', [DeviceTelemetryController::class, 'latest'])->name('devices.telemetry.latest');
    Route::get('/api/devices/{device}/readings', [DeviceTelemetryController::class, 'readings'])->name('devices.telemetry.readings');
    Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/settings/telegram-test', [SettingsController::class, 'testTelegram'])->name('settings.telegram-test');
    Route::get('/docs', DocsController::class)->name('docs.show');
    Route::post('/docs/mqtt-test', MqttConnectionTestController::class)->middleware('throttle:6,1')->name('docs.mqtt-test');
});
