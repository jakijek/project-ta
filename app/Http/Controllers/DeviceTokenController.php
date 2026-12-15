<?php

namespace App\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DeviceTokenController extends Controller
{
    public function __invoke(Request $request, Device $device): RedirectResponse
    {
        abort_unless($device->user_id === $request->user()->id, 403);

        if ($device->device_type !== 'camera') {
            return redirect()->route('devices.index')->with('status', 'Node sensor tidak memakai token — hanya node kamera yang perlu token upload.');
        }

        $token = Str::random(64);
        $device->forceFill(['token_hash' => Hash::make($token)])->save();

        return redirect()->route('devices.index')->with('device_token_rotated', [
            'name' => $device->name,
            'mqtt_key' => $device->mqtt_key,
            'token' => $token,
        ]);
    }
}
