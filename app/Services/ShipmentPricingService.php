<?php

namespace App\Services;

use App\Models\PricingConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Cotización de envíos del lado del servidor.
 *
 * El precio ya NO se confía al cliente: el backend geocodifica origen y
 * destino, calcula la distancia por calle (Google Directions si hay key,
 * OSRM como respaldo) y aplica la tarifa de pricing_configs — la misma
 * que edita el admin. Si algo falla devuelve null y el llamador decide
 * el fallback.
 */
class ShipmentPricingService
{
    /**
     * @return array{km:float,amount:float,base:float,km_rate:float,per_lb:float,weight_lb:float,weight_price:float,surcharge:float}|null
     */
    public function quote(?string $originAddr, ?string $destAddr, ?string $serviceType, ?string $deliveryMode, $weight = null, ?string $weightUnit = null, array $packages = [], ?float $originLat = null, ?float $originLng = null, ?float $destLat = null, ?float $destLng = null): ?array
    {
        $origin = ($originLat !== null && $originLng !== null)
            ? ['lat' => $originLat, 'lng' => $originLng]
            : $this->geocode($originAddr);
        $dest = ($destLat !== null && $destLng !== null)
            ? ['lat' => $destLat, 'lng' => $destLng]
            : $this->geocode($destAddr);
        if (! $origin || ! $dest) {
            return null;
        }

        $km = $this->routeKm($origin, $dest);
        if ($km === null || $km <= 0) {
            return null;
        }

        $cfg = PricingConfig::current();
        $rates = $cfg->service_rates ?? [];
        $rate = $rates[$serviceType] ?? [];
        $base = (float) ($rate['base'] ?? 0);
        $kmRate = (float) ($rate['per_km'] ?? 0) ?: (float) ($cfg->per_km ?? 0);
        $perLb = (float) ($rate['per_lb'] ?? 0);

        $kmPrice = $base + $km * $kmRate;

        // Peso facturable: por bulto se cobra el mayor entre peso real y
        // peso dimensional (L×W×H ÷ dim_divisor), igual que el calculador
        // del admin. Se multiplica por la tarifa per_lb del servicio.
        $billableLb = $this->billableWeightLb($packages, $weight, $weightUnit, $cfg);
        $weightPrice = $billableLb * $perLb;
        $price = $kmPrice + $weightPrice;

        $sur = $cfg->surcharges[$deliveryMode] ?? $cfg->surcharges['standard'] ?? null;
        $surcharge = 0.0;
        if ($sur && $price > 0) {
            $surcharge = ($sur['type'] ?? 'percent') === 'fixed'
                ? (float) ($sur['value'] ?? 0)
                : $price * (float) ($sur['value'] ?? 0) / 100;
        }

        return [
            'km' => round($km, 2),
            'amount' => round($price + $surcharge, 2),
            'base' => $base,
            'km_rate' => $kmRate,
            'per_lb' => $perLb,
            'weight_lb' => round($billableLb, 2),
            'weight_price' => round($weightPrice, 2),
            'surcharge' => round($surcharge, 2),
        ];
    }

    /**
     * Peso facturable total en libras. Usa los bultos (packages) si vienen;
     * si no, el peso suelto del envío. Por bulto: max(peso real, dim/166).
     */
    private function billableWeightLb(array $packages, $weight, ?string $weightUnit, PricingConfig $cfg): float
    {
        $toLb = fn ($v, $u) => (float) $v * (($u ?? 'kg') === 'lb' ? 1 : 2.20462);
        $divisor = (float) ($cfg->dim_divisor ?? 166);
        if ($divisor <= 0) {
            $divisor = 166;
        }

        $items = [];
        foreach ($packages as $p) {
            if (! is_array($p)) {
                continue;
            }
            $w = $p['weight'] ?? null;
            $l = $p['length_cm'] ?? null;
            $wd = $p['width_cm'] ?? null;
            $h = $p['height_cm'] ?? null;
            if ($w === null && (! $l || ! $wd || ! $h)) {
                continue;
            }
            $items[] = [
                'w' => $w !== null ? (float) $w : null,
                'u' => $p['weight_unit'] ?? 'kg',
                'l' => $l !== null ? (float) $l : null,
                'wd' => $wd !== null ? (float) $wd : null,
                'h' => $h !== null ? (float) $h : null,
            ];
        }
        if (! $items && $weight !== null) {
            $items[] = ['w' => (float) $weight, 'u' => $weightUnit ?? 'kg', 'l' => null, 'wd' => null, 'h' => null];
        }

        $total = 0.0;
        foreach ($items as $it) {
            $actual = $it['w'] !== null ? $toLb($it['w'], $it['u']) : 0.0;
            $dim = 0.0;
            if ($it['l'] && $it['wd'] && $it['h']) {
                $dim = (($it['l'] / 2.54) * ($it['wd'] / 2.54) * ($it['h'] / 2.54)) / $divisor;
            }
            $total += max($actual, $dim);
        }

        return $total;
    }

    /** Dirección "calle, ciudad, país" -> ['lat'=>x,'lng'=>y] o null. */
    private function geocode(?string $address): ?array
    {
        $address = trim((string) $address);
        if ($address === '') {
            return null;
        }

        // Google Places devuelve formatos redundantes tipo
        // "Valencia, Carabobo, Venezuela, Valencia, VE" que Nominatim no
        // entiende — se reintenta con los últimos componentes ("Valencia, VE").
        $parts = array_values(array_filter(array_map('trim', explode(',', $address))));
        $queries = [$address];
        if (count($parts) > 2) {
            $queries[] = implode(', ', array_slice($parts, -2));
        }

        foreach (array_unique($queries) as $q) {
            $hit = $this->geocodeQuery($q);
            if ($hit) {
                return $hit;
            }
        }

        return null;
    }

    /** Geocodifica una consulta simple: Google → Nominatim, con cache. */
    private function geocodeQuery(string $address): ?array
    {
        $cacheKey = 'srv-geocode:'.md5(mb_strtolower($address));
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // 1) Google Geocoding si hay key configurada.
        $key = config('services.google_maps.key');
        if ($key) {
            try {
                $res = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/geocode/json', [
                    'address' => $address,
                    'language' => 'es',
                    'key' => $key,
                ]);
                $loc = $res->json()['results'][0]['geometry']['location'] ?? null;
                if ($res->ok() && $loc) {
                    $hit = ['lat' => (float) $loc['lat'], 'lng' => (float) $loc['lng']];
                    Cache::put($cacheKey, $hit, now()->addDays(7));
                    return $hit;
                }
            } catch (\Throwable) {
                // sigue al respaldo
            }
        }

        // 2) Nominatim (OpenStreetMap), igual que el proxy del chofer.
        try {
            $res = Http::timeout(10)
                ->withHeaders(['User-Agent' => 'tr3slog-pricing/1.0 (ops@tr3slog.com)'])
                ->get('https://nominatim.openstreetmap.org/search', [
                    'q' => $address,
                    'format' => 'json',
                    'limit' => 1,
                ]);
            $hit = $res->json()[0] ?? null;
            if ($hit) {
                $out = ['lat' => (float) $hit['lat'], 'lng' => (float) $hit['lon']];
                Cache::put($cacheKey, $out, now()->addDays(7));
                return $out;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /** Distancia por calles en km entre dos puntos. Google Directions → OSRM. */
    private function routeKm(array $from, array $to): ?float
    {
        $key = config('services.google_maps.key');
        if ($key) {
            try {
                $res = Http::timeout(10)->get('https://maps.googleapis.com/maps/api/directions/json', [
                    'origin' => $from['lat'].','.$from['lng'],
                    'destination' => $to['lat'].','.$to['lng'],
                    'mode' => 'driving',
                    'key' => $key,
                ]);
                $meters = collect($res->json()['routes'][0]['legs'] ?? [])->sum(fn ($l) => $l['distance']['value'] ?? 0);
                if ($res->ok() && $meters > 0) {
                    return $meters / 1000;
                }
            } catch (\Throwable) {
            }
        }

        // Respaldo: OSRM público.
        try {
            $coords = $from['lng'].','.$from['lat'].';'.$to['lng'].','.$to['lat'];
            $res = Http::timeout(15)
                ->withHeaders(['User-Agent' => 'tr3slog-pricing/1.0'])
                ->get("https://router.project-osrm.org/route/v1/driving/{$coords}", ['overview' => 'false']);
            $meters = $res->json()['routes'][0]['distance'] ?? null;
            if ($res->ok() && $meters > 0) {
                return $meters / 1000;
            }
        } catch (\Throwable) {
        }

        // Sin ruta por calles (p. ej. internacional sin conexión vial en
        // OSM): estimación por distancia en línea recta × factor de vía.
        return $this->estimateKm($from, $to);
    }

    /** Distancia estimada: gran círculo × 1.35 (factor típico de carretera). */
    private function estimateKm(array $from, array $to): float
    {
        $r = 6371.0;
        $dLat = deg2rad($to['lat'] - $from['lat']);
        $dLng = deg2rad($to['lng'] - $from['lng']);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($from['lat'])) * cos(deg2rad($to['lat'])) * sin($dLng / 2) ** 2;
        $straight = $r * 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($straight * 1.35, 2);
    }
}
