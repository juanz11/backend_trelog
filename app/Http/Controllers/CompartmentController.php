<?php

namespace App\Http\Controllers;

use App\Models\Compartment;
use App\Models\Station;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CompartmentController extends Controller
{
    private const STATUSES = [
        Compartment::STATUS_AVAILABLE,
        Compartment::STATUS_OCCUPIED,
        Compartment::STATUS_SECURITY_BLOCKED,
    ];

    public function store(Request $request, Station $station): JsonResponse
    {
        $data = $request->validate([
            'label' => [
                'required', 'string', 'max:50',
                Rule::unique('compartments', 'label')->where('station_id', $station->id),
            ],
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'vehicle_id' => ['nullable', 'exists:vehicles,id'],
            'manifest_id' => ['nullable', 'exists:manifests,id'],
            'blocked_reason' => ['required_if:status,' . Compartment::STATUS_SECURITY_BLOCKED, 'string', 'max:255'],
        ]);

        $compartment = $station->compartments()->create($data);

        return response()->json($this->serialize($compartment), 201);
    }

    public function update(Request $request, Compartment $compartment): JsonResponse
    {
        $data = $request->validate([
            'label' => [
                'sometimes', 'required', 'string', 'max:50',
                Rule::unique('compartments', 'label')->where('station_id', $compartment->station_id)->ignore($compartment->id),
            ],
            'status' => ['sometimes', Rule::in(self::STATUSES)],
            'vehicle_id' => ['nullable', 'exists:vehicles,id'],
            'manifest_id' => ['nullable', 'exists:manifests,id'],
            'blocked_reason' => ['nullable', 'string', 'max:255'],
        ]);

        if (($data['status'] ?? $compartment->status) === Compartment::STATUS_SECURITY_BLOCKED
            && empty($data['blocked_reason'] ?? $compartment->blocked_reason)) {
            return response()->json(['message' => 'Indique el motivo del bloqueo de seguridad.'], 422);
        }

        if (($data['status'] ?? null) && $data['status'] !== Compartment::STATUS_SECURITY_BLOCKED) {
            $data['blocked_reason'] = null;
        }

        $compartment->update($data);

        return response()->json($this->serialize($compartment->fresh()));
    }

    public function destroy(Compartment $compartment): JsonResponse
    {
        $compartment->delete();

        return response()->json(['message' => 'Compartimento eliminado.']);
    }

    private function serialize(Compartment $compartment): array
    {
        $compartment->refresh();
        $compartment->loadMissing(['vehicle:id,driver_profile_id,label,plate', 'manifest:id,code,status']);

        return $compartment->toArray();
    }
}
