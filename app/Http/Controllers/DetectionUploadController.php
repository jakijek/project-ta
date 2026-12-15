<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDetectionUploadRequest;
use App\Jobs\ProcessBananaDetection;
use App\Models\Detection;
use Illuminate\Http\JsonResponse;

class DetectionUploadController extends Controller
{
    public function __invoke(StoreDetectionUploadRequest $request): JsonResponse
    {
        $path = $request->file('image')->store('detections/originals', 'local');
        $detection = Detection::create(['user_id' => $request->user()->id, 'source' => 'manual', 'status' => 'queued', 'original_path' => $path]);
        ProcessBananaDetection::dispatch($detection->id);

        return response()->json(['detection_id' => $detection->id, 'status' => 'queued'], 202);
    }
}
