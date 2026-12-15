<?php

namespace App\Http\Controllers;

use App\Models\Detection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(): View
    {
        // Dua peran perangkat: node sensor (ESP32 Dev + DHT22/gas) mengirim telemetry,
        // node kamera (ESP32-CAM) hanya mengambil citra saat diperintah. Per user.
        $device = $this->userDeviceQuery()->where('device_type', 'sensor')->with('latestState')->orderBy('name')->first()
            ?? $this->userDeviceQuery()->with('latestState')->orderBy('name')->first();
        $latestState = $device?->latestState;
        $isOnline = $device?->last_seen_at?->gte(now()->subSeconds(20)) ?? false;
        $camera = $this->userDeviceQuery()->where('device_type', 'camera')->with('latestState')->orderByDesc('last_seen_at')->first();
        $isCameraOnline = $camera?->last_seen_at?->gte(now()->subSeconds(20)) ?? false;
        $latestDetection = Detection::query()->where('user_id', auth()->id())->with('objects')->latest()->first();
        $recentDetections = Detection::query()->where('user_id', auth()->id())->latest()->limit(5)->get();
        $fanState = $device ? ($latestState?->raw_payload['fan_state'] ?? \Illuminate\Support\Facades\Cache::get("device:{$device->id}:fan_state", 'off')) : 'off';

        return view('dashboard', compact('device', 'latestState', 'isOnline', 'camera', 'isCameraOnline', 'latestDetection', 'recentDetections', 'fanState'));
    }
}
