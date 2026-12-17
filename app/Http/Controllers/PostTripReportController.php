<?php

namespace App\Http\Controllers;

use App\Models\PostTripReport;
use App\Services\SignatureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PostTripReportController extends Controller
{
    public function __construct(private SignatureService $signatures) {}

    /** Reportes post-viaje del chofer autenticado. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(
            PostTripReport::where('driver_id', $request->user()->id)
                ->latest('submitted_at')
                ->get()
        );
    }

    /**
     * Cierre de ruta: odómetro final, nivel de combustible/batería, daños
     * nuevos detectados y entregas no realizadas. Foto y firma opcionales.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['nullable', 'integer', 'exists:vehicles,id'],
            'manifest_id' => ['nullable', 'integer', 'exists:manifests,id'],
            'route_id' => ['nullable', 'integer', 'exists:routes,id'],
            'odometer_end' => ['required', 'integer', 'min:0'],
            'fuel_battery_level' => ['required', 'integer', 'min:0', 'max:100'],
            'new_damage' => ['required', 'boolean'],
            'damage_note' => ['required_if:new_damage,1,true', 'nullable', 'string', 'max:500'],
            'damage_photo' => ['nullable', 'image', 'max:8192'],
            'undelivered_count' => ['required', 'integer', 'min:0'],
            'undelivered_note' => ['nullable', 'string', 'max:500'],
            'signature' => ['nullable', 'image', 'mimes:png,jpg,jpeg,svg,webp', 'max:4096'],
            'signature_base64' => ['nullable', 'string', 'max:6000000'],
        ]);

        $photoPath = null;
        if ($request->hasFile('damage_photo')) {
            $ext = $request->file('damage_photo')->guessExtension() ?: 'jpg';
            $photoPath = 'post-trip/' . now()->format('Y/m') . '/' . Str::uuid() . '.' . $ext;
            Storage::disk('public')->put($photoPath, $request->file('damage_photo')->get());
        }

        $signature = null;
        if ($request->hasFile('signature')) {
            $signature = $this->signatures->captureFile($request->file('signature'), $request->user());
        } elseif (! empty($data['signature_base64'])) {
            $signature = $this->signatures->captureBase64($data['signature_base64'], $request->user());
        }

        $report = PostTripReport::create([
            'driver_id' => $request->user()->id,
            'vehicle_id' => $data['vehicle_id'] ?? null,
            'manifest_id' => $data['manifest_id'] ?? null,
            'route_id' => $data['route_id'] ?? null,
            'odometer_end' => $data['odometer_end'],
            'fuel_battery_level' => $data['fuel_battery_level'],
            'new_damage' => (bool) $data['new_damage'],
            'damage_note' => $data['damage_note'] ?? null,
            'damage_photo_path' => $photoPath,
            'undelivered_count' => $data['undelivered_count'],
            'undelivered_note' => $data['undelivered_note'] ?? null,
            'signature_id' => $signature?->id,
            'submitted_at' => now(),
        ]);

        return response()->json($report, 201);
    }

    /** Reportes post-viaje para Web Operations (drivers.manage). */
    public function opsIndex(): JsonResponse
    {
        return response()->json(
            PostTripReport::with(['driver:id,name', 'vehicle:id,label,plate', 'signature'])
                ->latest('submitted_at')
                ->limit(100)
                ->get()
        );
    }
}
