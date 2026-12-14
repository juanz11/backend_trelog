<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cobro con PayPal Checkout (Orders v2). El servidor crea la orden con el
 * monto que él calcula y, antes de crear el envío, la captura y comprueba
 * que se cobró ese mismo monto.
 */
class PayPalService
{
    public function ready(): bool
    {
        return (bool) (config('services.paypal.client_id') && config('services.paypal.secret'));
    }

    private function baseUrl(): string
    {
        return config('services.paypal.mode') === 'live'
            ? 'https://api-m.paypal.com'
            : 'https://api-m.sandbox.paypal.com';
    }

    private function token(): string
    {
        $key = 'paypal_token_'.md5(config('services.paypal.client_id').config('services.paypal.mode'));

        return Cache::remember($key, now()->addMinutes(30), function () {
            $res = Http::asForm()
                ->withBasicAuth(config('services.paypal.client_id'), config('services.paypal.secret'))
                ->post($this->baseUrl().'/v1/oauth2/token', ['grant_type' => 'client_credentials'])
                ->throw();

            return $res->json('access_token');
        });
    }

    private function api()
    {
        return Http::withToken($this->token())->acceptJson()->asJson();
    }

    public function currency(): string
    {
        return strtoupper(config('services.paypal.currency', 'USD'));
    }

    public function createOrder(float $amount, int $userId): array
    {
        $res = $this->api()->post($this->baseUrl().'/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'amount' => ['currency_code' => $this->currency(), 'value' => number_format($amount, 2, '.', '')],
                'custom_id' => (string) $userId,
                'description' => 'Envío TR3SLOG',
            ]],
        ])->throw();

        return ['id' => $res->json('id'), 'amount' => round($amount, 2), 'currency' => $this->currency()];
    }

    /**
     * Captura la orden aprobada por el cliente (o reutiliza la captura si ya
     * se hizo) y verifica dueño y monto. Nunca captura si el monto no cuadra.
     */
    public function captureVerified(string $orderId, float $expectedAmount, int $userId): array
    {
        if (! $this->ready()) {
            return ['ok' => false, 'message' => 'Los pagos con PayPal no están disponibles en este momento.'];
        }

        try {
            $order = $this->api()->get($this->baseUrl().'/v2/checkout/orders/'.urlencode($orderId))->throw()->json();
            $unit = $order['purchase_units'][0] ?? [];

            if ((string) ($unit['custom_id'] ?? '') !== (string) $userId) {
                return ['ok' => false, 'message' => 'La orden de PayPal no pertenece a este usuario.'];
            }
            if (strtoupper($unit['amount']['currency_code'] ?? '') !== $this->currency()
                || (int) round(((float) ($unit['amount']['value'] ?? 0)) * 100) !== (int) round($expectedAmount * 100)) {
                return ['ok' => false, 'message' => 'El monto de PayPal no coincide con el envío. Vuelve a pagar.'];
            }

            if (($order['status'] ?? null) === 'APPROVED') {
                $order = $this->api()
                    ->withHeaders(['PayPal-Request-Id' => 'capture-'.$orderId])
                    ->post($this->baseUrl().'/v2/checkout/orders/'.urlencode($orderId).'/capture', (object) [])
                    ->throw()->json();
            }

            $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;
            if (($order['status'] ?? null) !== 'COMPLETED' || ($capture['status'] ?? null) !== 'COMPLETED') {
                return ['ok' => false, 'message' => 'El pago con PayPal no se completó (estado: '.($capture['status'] ?? $order['status'] ?? '—').').'];
            }
            if ((int) round(((float) ($capture['amount']['value'] ?? 0)) * 100) !== (int) round($expectedAmount * 100)) {
                return ['ok' => false, 'message' => 'El monto cobrado por PayPal no coincide con el envío.'];
            }

            return ['ok' => true, 'capture_id' => $capture['id'] ?? null, 'amount' => (float) $capture['amount']['value']];
        } catch (\Throwable $e) {
            Log::warning('PayPal capture failed', ['order' => $orderId, 'error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'No se pudo verificar el pago con PayPal. Inténtalo de nuevo.'];
        }
    }
}
