<?php

namespace App\Http\Controllers;

use App\Models\Detection;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DetectionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): View
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:queued,processing,completed,failed'],
            'source' => ['nullable', 'in:manual,device,threshold,test'],
            'class' => ['nullable', 'string', 'max:100'],
        ]);
        $detections = Detection::query()
            ->where('user_id', auth()->id())
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['source'] ?? null, fn ($query, $source) => $query->where('source', $source))
            ->when($filters['class'] ?? null, fn ($query, $class) => $query->where('dominant_class', 'like', "%{$class}%"))
            ->latest()->paginate(15)->withQueryString();

        return view('detections.index', compact('detections', 'filters'));
    }

    /**
     * Display the specified resource.
     */
    public function show(Detection $detection): View
    {
        abort_unless($detection->user_id === auth()->id(), 404);

        return view('detections.show', ['detection' => $detection->load('objects')]);
    }
}
