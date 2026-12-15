<?php

namespace App\Http\Middleware;

use App\Models\Device;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateDeviceToken
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $deviceKey = $request->input('device_id');
        $device = is_string($deviceKey) ? Device::where('mqtt_key', $deviceKey)->first() : null;
        if (! $token || ! $device || ! Hash::check($token, $device->token_hash)) {
            return response()->json(['error' => ['code' => 'invalid_device_token', 'message' => 'Token perangkat tidak sah.']], 401);
        }
        $request->attributes->set('authenticated_device', $device);

        return $next($request);
    }
}
