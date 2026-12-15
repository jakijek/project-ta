<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class AiInferenceService
{
    /** @return array<string, mixed> */
    public function predict(string $path, string $requestId): array
    {
        $response = Http::withHeaders(['X-Internal-Token' => (string) config('services.ai.token')])
            ->connectTimeout(3)->timeout(120)->retry(2, 500, throw: false)
            ->attach('image', Storage::disk('local')->get($path), basename($path))
            ->post(rtrim((string) config('services.ai.url'), '/').'/predict', ['request_id' => $requestId, 'confidence' => config('services.ai.confidence')]);

        if (! $response->successful()) {
            throw new ConnectionException('AI service returned HTTP '.$response->status());
        }

        return $response->json();
    }
}
