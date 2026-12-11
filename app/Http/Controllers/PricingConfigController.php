<?php

namespace App\Http\Controllers;

use App\Models\PricingConfig;
use App\Services\ShipmentPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PricingConfigController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(PricingConfig::current());
    }

    /**
     * Cotización previa del envío (misma fórmula que usa el cobro):
     * distancia real + peso facturable + tarifa del admin.
     */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'origin' => 'required|string|max:500',
            'destination' => 'required|string|max:500',
            'service_type' => 'nullable|string|max:100',
            'delivery_mode' => 'nullable|string|max:50',
            'weight' => 'nullable|numeric|min:0',
            'weight_unit' => 'nullable|string|in:kg,lb',
            'packages' => 'nullable|array',
            'packages.*.weight' => 'nullable|numeric|min:0',
            'packages.*.weight_unit' => 'nullable|string|in:kg,lb',
            'packages.*.length_cm' => 'nullable|numeric|min:0',
            'packages.*.width_cm' => 'nullable|numeric|min:0',
            'packages.*.height_cm' => 'nullable|numeric|min:0',
            'origin_lat' => 'nullable|numeric|between:-90,90',
            'origin_lng' => 'nullable|numeric|between:-180,180',
            'dest_lat' => 'nullable|numeric|between:-90,90',
            'dest_lng' => 'nullable|numeric|between:-180,180',
        ]);

        $quote = app(ShipmentPricingService::class)->quote(
            $data['origin'], $data['destination'],
            $data['service_type'] ?? null, $data['delivery_mode'] ?? null,
            $data['weight'] ?? null, $data['weight_unit'] ?? null, $data['packages'] ?? [],
            isset($data['origin_lat'], $data['origin_lng']) ? (float) $data['origin_lat'] : null,
            isset($data['origin_lng']) ? (float) $data['origin_lng'] : null,
            isset($data['dest_lat']) ? (float) $data['dest_lat'] : null,
            isset($data['dest_lng']) ? (float) $data['dest_lng'] : null,
        );

        if (! $quote) {
            return response()->json([
                'message' => 'No se pudo cotizar el envío (revisa las direcciones).',
            ], 422);
        }

        return response()->json(['quote' => $quote]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dim_divisor' => 'required|numeric|min:1',
            'per_km' => 'nullable|numeric|min:0',
            'service_rates.*.per_km' => 'nullable|numeric|min:0',
            'service_limits' => 'nullable|array',
            'service_limits.*' => 'nullable|numeric|min:0',
            'service_rates' => 'nullable|array',
            'service_rates.*.base' => 'nullable|numeric|min:0',
            'service_rates.*.per_lb' => 'nullable|numeric|min:0',
            'surcharges' => 'nullable|array',
            'surcharges.*.type' => 'nullable|string|in:percent,fixed',
            'surcharges.*.value' => 'nullable|numeric|min:0',
            'policies' => 'nullable|array',
            'policies.cancellation.percent' => 'nullable|numeric|min:0|max:100',
            'policies.cancellation.picked_up_percent' => 'nullable|numeric|min:0|max:100',
            'policies.cancellation.recobro_percent' => 'nullable|numeric|min:0|max:100',
            'policies.cancellation.window_hours' => 'nullable|numeric|min:0',
            'policies.cancellation.tolerance_minutes' => 'nullable|numeric|min:0',
        ]);

        $config = PricingConfig::current();
        $config->update($data);

        return response()->json($config);
    }
}
