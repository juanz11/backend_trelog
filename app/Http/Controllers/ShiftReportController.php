<?php

namespace App\Http\Controllers;

use App\Models\ShiftReport;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Reportes diarios de cierre de turno para Web Operations. */
class ShiftReportController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            ShiftReport::with('driver:id,name')
                ->latest('check_out_at')
                ->limit(200)
                ->get()
                ->makeHidden('payload')
        );
    }

    public function show(ShiftReport $shiftReport): JsonResponse
    {
        return response()->json($shiftReport->load('driver:id,name'));
    }

    /** Exporta el reporte como CSV descargable. */
    public function export(ShiftReport $shiftReport): StreamedResponse
    {
        $r = $shiftReport->load('driver:id,name');

        return response()->streamDownload(function () use ($r) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Reporte de cierre de turno', $r->report_date?->toDateString()]);
            fputcsv($out, ['Chofer', $r->driver?->name ?? $r->driver_id]);
            fputcsv($out, []);
            fputcsv($out, ['Check-in', $r->check_in_at?->toIso8601String()]);
            fputcsv($out, ['Check-out', $r->check_out_at?->toIso8601String()]);
            fputcsv($out, ['Minutos de turno', $r->shift_minutes]);
            fputcsv($out, ['Manifiestos', "{$r->manifests_completed}/{$r->manifests_total}"]);
            fputcsv($out, ['Odómetro inicio', $r->odometer_start]);
            fputcsv($out, ['Odómetro fin', $r->odometer_end]);
            fputcsv($out, ['Km recorridos', $r->km_driven]);
            fputcsv($out, ['Combustible/batería %', $r->fuel_battery_level]);
            fputcsv($out, ['Inspecciones', "{$r->inspections_count} (críticas: {$r->inspections_critical})"]);
            fputcsv($out, ['Custodia retirados', $r->custody_removed]);
            fputcsv($out, ['Custodia devueltos', $r->custody_returned]);
            fputcsv($out, ['Entregas manuales', $r->custody_manual]);
            fputcsv($out, ['Entregas no realizadas', $r->undelivered_count]);
            fputcsv($out, []);
            fputcsv($out, ['Custodia', 'Acción', 'Hora', 'Manual', 'Hash']);
            foreach (($r->payload['custody'] ?? []) as $c) {
                fputcsv($out, [$c['item'], $c['action'], $c['at'], $c['manual'] ? 'sí' : 'no', substr((string) $c['hash'], 0, 16)]);
            }
            fclose($out);
        }, "shift-report-{$r->id}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
