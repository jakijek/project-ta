<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class DocsController extends Controller
{
    public function __invoke(): View
    {
        $devices = $this->userDeviceQuery()
            ->orderByRaw("CASE device_type WHEN 'sensor' THEN 0 WHEN 'camera' THEN 1 ELSE 2 END")
            ->orderBy('name')
            ->get(['name', 'mqtt_key']);

        return view('docs', [
            'devices' => $devices,
            'mqtt' => $this->mqttConfig(),
        ]);
    }
}
