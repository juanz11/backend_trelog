<?php

namespace App\Http\Controllers;

use App\Models\Station;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StationController extends Controller
{
    public function index(): JsonResponse
    {
        $stations = Station::with([
            'compartments.vehicle:id,driver_profile_id,label,plate',
            'compartments.manifest:id,code,status',
        ])->orderBy('hub')->orderBy('code')->get();

        return response()->json($stations);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', 'unique:stations,code'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in([Station::TYPE_KEY, Station::TYPE_MAILBOX])],
            'hub' => ['nullable', 'string', 'max:255'],
            'active' => ['nullable', 'boolean'],
        ]);

        $station = Station::create($data);
        $station->setRelation('compartments', collect());

        return response()->json($station, 201);
    }

    public function update(Request $request, Station $station): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:50', Rule::unique('stations', 'code')->ignore($station->id)],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['sometimes', Rule::in([Station::TYPE_KEY, Station::TYPE_MAILBOX])],
            'hub' => ['nullable', 'string', 'max:255'],
            'active' => ['nullable', 'boolean'],
        ]);

        $station->update($data);

        return response()->json(
            $station->load(['compartments.vehicle:id,driver_profile_id,label,plate', 'compartments.manifest:id,code,status'])
        );
    }

    public function destroy(Station $station): JsonResponse
    {
        $station->delete();

        return response()->json(['message' => 'Estación eliminada.']);
    }
}
