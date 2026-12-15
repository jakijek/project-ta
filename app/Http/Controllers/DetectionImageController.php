<?php

namespace App\Http\Controllers;

use App\Models\Detection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

class DetectionImageController extends Controller
{
    public function __invoke(Detection $detection, string $variant): Response
    {
        abort_unless(in_array($variant, ['original', 'annotated'], true), 404);
        abort_unless($detection->user_id === auth()->id(), 404);
        $path = $variant === 'annotated' ? $detection->annotated_path : $detection->original_path;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response(Storage::disk('local')->get($path), 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="'.basename($path).'"',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
