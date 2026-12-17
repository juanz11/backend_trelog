<?php

namespace App\Services;

use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleInspection;
use App\Models\VehicleInspectionItem;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Inspección vehicular pre-viaje: 4 fotos obligatorias + checklist de 14
 * puntos + firma. Un ítem marcado como 'critical' pone el vehículo en
 * Safety Hold (safety_hold) — bloquea el inicio de ruta hasta que
 * Operations libere la retención.
 */
class VehicleInspectionService
{
    public const DISK = 'public';
    public const DIRECTORY = 'vehicle-inspections';
    public const PHOTO_KEYS = ['photo_front', 'photo_rear', 'photo_left', 'photo_right'];

    public function __construct(private SignatureService $signatures) {}

    /**
     * Guarda la inspección completa en una transacción. $photos mapea
     * photo_front|photo_rear|photo_left|photo_right → UploadedFile.
     * $signaturePayload: UploadedFile o string base64 (canvas).
     */
    public function submit(User $driver, Vehicle $vehicle, array $items, array $photos, UploadedFile|string|null $signaturePayload, int $odometerStart, ?int $routeId): VehicleInspection
    {
        $normalized = $this->normalizeItems($items);
        $hasCritical = collect($normalized)->contains('status', VehicleInspectionItem::STATUS_CRITICAL);

        return DB::transaction(function () use ($driver, $vehicle, $normalized, $photos, $signaturePayload, $odometerStart, $routeId, $hasCritical) {
            $paths = [];
            foreach ($photos as $key => $file) {
                $paths[$key . '_path'] = $this->storePhoto($file);
            }

            $signature = match (true) {
                $signaturePayload instanceof UploadedFile => $this->signatures->captureFile($signaturePayload, $driver),
                is_string($signaturePayload) && $signaturePayload !== '' => $this->signatures->captureBase64($signaturePayload, $driver),
                default => null,
            };

            $inspection = VehicleInspection::create([
                'driver_id' => $driver->id,
                'vehicle_id' => $vehicle->id,
                'delivery_route_id' => $routeId,
                'odometer_start' => $odometerStart,
                'photo_front_path' => $paths['photo_front_path'],
                'photo_rear_path' => $paths['photo_rear_path'],
                'photo_left_path' => $paths['photo_left_path'],
                'photo_right_path' => $paths['photo_right_path'],
                'signature_id' => $signature?->id,
                'has_critical_defect' => $hasCritical,
                'submitted_at' => now(),
            ]);

            foreach ($normalized as $item) {
                $inspection->items()->create($item);
            }

            if ($hasCritical) {
                $criticalKeys = collect($normalized)
                    ->where('status', VehicleInspectionItem::STATUS_CRITICAL)
                    ->pluck('key')
                    ->implode(', ');
                $vehicle->forceFill([
                    'safety_hold' => true,
                    'safety_hold_reason' => "Defecto crítico en inspección #{$inspection->id}: {$criticalKeys}",
                    'safety_hold_at' => now(),
                ])->save();
            }

            return $inspection->load('items');
        });
    }

    /**
     * Vehículo del chofer retenido por seguridad. Si se conoce la etiqueta/
     * placa de la unidad de la ruta, solo cuenta el hold de ESA unidad; si
     * no, cualquier vehículo del chofer en hold bloquea.
     */
    public function heldVehicleFor(User $driver, ?string $vehicleLabel = null): ?Vehicle
    {
        $all = Vehicle::whereHas('driverProfile', fn ($q) => $q->where('user_id', $driver->id))->get();
        $held = $all->where('safety_hold', true);

        if ($held->isEmpty()) {
            return null;
        }
        // Con una sola unidad la ruta siempre usa esa: el hold aplica aunque
        // el string de la ruta no coincida exactamente con label/plate.
        if ($all->count() === 1 || $vehicleLabel === null || trim($vehicleLabel) === '') {
            return $held->first();
        }

        $needle = mb_strtolower(trim($vehicleLabel));

        return $held->first(function (Vehicle $v) use ($needle) {
            foreach ([$v->label, $v->plate] as $candidate) {
                $c = mb_strtolower((string) $candidate);
                if ($c !== '' && (str_contains($needle, $c) || str_contains($c, $needle))) {
                    return true;
                }
            }
            return false;
        });
    }

    /** Libera el Safety Hold (Operations, tras resolver el defecto). */
    public function release(Vehicle $vehicle): Vehicle
    {
        $vehicle->forceFill([
            'safety_hold' => false,
            'safety_hold_reason' => null,
            'safety_hold_at' => null,
        ])->save();

        return $vehicle;
    }

    /**
     * Exige los 14 ítems con estado válido. Devuelve filas normalizadas.
     */
    private function normalizeItems(array $items): array
    {
        $byKey = collect($items)->keyBy('key');
        $missing = collect(VehicleInspectionItem::ITEM_KEYS)->filter(fn ($k) => ! $byKey->has($k));

        if ($missing->isNotEmpty()) {
            throw new DomainException('Checklist incompleto: ' . $missing->implode(', '));
        }

        return collect(VehicleInspectionItem::ITEM_KEYS)->map(function (string $key) use ($byKey) {
            $item = $byKey->get($key);
            $status = $item['status'] ?? null;
            if (! in_array($status, VehicleInspectionItem::STATUSES, true)) {
                throw new DomainException("Estado inválido para '{$key}'.");
            }
            $notes = isset($item['notes']) ? trim((string) $item['notes']) : null;
            if ($status !== VehicleInspectionItem::STATUS_OK && ($notes === null || $notes === '')) {
                throw new DomainException("El ítem '{$key}' marcado como defecto requiere una nota.");
            }
            return ['key' => $key, 'status' => $status, 'notes' => $notes ?: null];
        })->all();
    }

    private function storePhoto(UploadedFile $file): string
    {
        $ext = $file->guessExtension() ?: 'jpg';
        $path = self::DIRECTORY . '/' . now()->format('Y/m') . '/' . Str::uuid() . '.' . $ext;
        Storage::disk(self::DISK)->put($path, $file->get());

        return $path;
    }
}
