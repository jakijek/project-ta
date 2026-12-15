<?php

namespace App\Http\Controllers;

use App\Services\MqttConnectionTester;
use Illuminate\Http\JsonResponse;

class MqttConnectionTestController extends Controller
{
    public function __invoke(MqttConnectionTester $tester): JsonResponse
    {
        return response()->json($tester->test());
    }
}
