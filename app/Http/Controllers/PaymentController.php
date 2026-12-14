<?php

namespace App\Http\Controllers;

use App\Services\PayPalService;
use App\Services\ShipmentPricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Stripe;
use Stripe\PaymentIntent;

class PaymentController extends Controller
{
    /**
     * Configura la API key de Stripe. Devuelve false si la librería no está
     * instalada en el servidor (falta `composer install`) o no hay key.
     */
    private static function stripeReady(): bool
    {
        if (! class_exists(Stripe::class)) {
            Log::error('stripe/stripe-php no está instalado: ejecuta composer install en el servidor.');

            return false;
        }
        if (! config('services.stripe.secret')) {
            return false;
        }
        Stripe::setApiKey(config('services.stripe.secret'));

        return true;
    }

    /**
     * Crea un PaymentIntent de Stripe para cobrar un envío con tarjeta.
     * El frontend confirma el pago con stripe.confirmCardPayment() y luego
     * crea el envío enviando el payment_intent_id; el backend lo verifica.
     */
    private const QUOTE_RULES = [
        'amount' => 'nullable|numeric|min:0.5|max:100000',
        'origin' => 'nullable|string|max:500',
        'destination' => 'nullable|string|max:500',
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
        'currency' => 'nullable|string|size:3',
        'origin_lat' => 'nullable|numeric|between:-90,90',
        'origin_lng' => 'nullable|numeric|between:-180,180',
        'dest_lat' => 'nullable|numeric|between:-90,90',
        'dest_lng' => 'nullable|numeric|between:-180,180',
    ];

    /**
     * Si llega la ruta, el monto lo calcula el SERVIDOR con la tarifa del
     * admin — el amount del cliente se ignora por seguridad.
     *
     * @return array{0: ?float, 1: ?array, 2: ?JsonResponse}
     */
    private function serverAmount(array $data): array
    {
        $quote = null;
        if (! empty($data['origin']) && ! empty($data['destination'])) {
            $quote = app(ShipmentPricingService::class)->quote(
                $data['origin'], $data['destination'],
                $data['service_type'] ?? null, $data['delivery_mode'] ?? null,
                $data['weight'] ?? null, $data['weight_unit'] ?? null, $data['packages'] ?? [],
                isset($data['origin_lat'], $data['origin_lng']) ? (float) $data['origin_lat'] : null,
                isset($data['origin_lat'], $data['origin_lng']) ? (float) $data['origin_lng'] : null,
                isset($data['dest_lat'], $data['dest_lng']) ? (float) $data['dest_lat'] : null,
                isset($data['dest_lat'], $data['dest_lng']) ? (float) $data['dest_lng'] : null,
            );
            if (! $quote) {
                return [null, null, response()->json(['message' => 'No se pudo cotizar el envío (revisa las direcciones).'], 422)];
            }
            $amount = (float) $quote['amount'];
        } else {
            $amount = (float) ($data['amount'] ?? 0);
        }

        if ($amount <= 0) {
            return [null, null, response()->json(['message' => 'Monto inválido.'], 422)];
        }

        return [$amount, $quote, null];
    }

    /**
     * Crea un PaymentIntent de Stripe para cobrar un envío con tarjeta.
     * El frontend confirma el pago con stripe.confirmCardPayment() y luego
     * crea el envío enviando el payment_intent_id; el backend lo verifica.
     */
    public function createIntent(Request $request): JsonResponse
    {
        $data = $request->validate(self::QUOTE_RULES);

        if (! self::stripeReady()) {
            return response()->json(['message' => 'Los pagos con tarjeta no están disponibles en este momento. Usa otro método de pago.'], 503);
        }

        [$amount, $quote, $error] = $this->serverAmount($data);
        if ($error) {
            return $error;
        }

        $amountCents = (int) round($amount * 100);
        $currency = strtolower($data['currency'] ?? config('services.stripe.currency', 'usd'));

        $intent = PaymentIntent::create([
            'amount' => $amountCents,
            'currency' => $currency,
            'automatic_payment_methods' => ['enabled' => true],
            'metadata' => ['user_id' => $request->user()->id],
        ]);

        return response()->json([
            'client_secret' => $intent->client_secret,
            'payment_intent_id' => $intent->id,
            'amount' => $amountCents / 100,
            'currency' => $currency,
            'quote' => $quote,
        ]);
    }

    /**
     * Crea una orden de PayPal con el monto calculado en servidor. El cliente
     * la aprueba con el botón de PayPal y el envío se crea enviando su id.
     */
    public function createPayPalOrder(Request $request, PayPalService $paypal): JsonResponse
    {
        $data = $request->validate(self::QUOTE_RULES);

        if (! $paypal->ready()) {
            return response()->json(['message' => 'Los pagos con PayPal no están disponibles en este momento. Usa otro método de pago.'], 503);
        }

        [$amount, $quote, $error] = $this->serverAmount($data);
        if ($error) {
            return $error;
        }

        try {
            $order = $paypal->createOrder($amount, $request->user()->id);
        } catch (\Throwable $e) {
            Log::warning('PayPal create order failed', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'No se pudo iniciar el pago con PayPal. Inténtalo de nuevo.'], 502);
        }

        return response()->json(['order_id' => $order['id'], 'amount' => $order['amount'], 'currency' => $order['currency'], 'quote' => $quote]);
    }

    /**
     * Verifica que un PaymentIntent existe, fue cobrado (succeeded) y el
     * monto coincide con el del envío. Lo usa ShipmentController@store.
     */
    public static function verifiedCharge(string $intentId, float $expectedAmount): array
    {
        if (! self::stripeReady()) {
            return ['ok' => false, 'message' => 'No se pudo verificar el pago con tarjeta en este momento.'];
        }

        $intent = PaymentIntent::retrieve($intentId);

        if ($intent->status !== 'succeeded') {
            return ['ok' => false, 'message' => 'El pago con tarjeta no se completó (estado: '.$intent->status.').'];
        }

        $paidCents = $intent->amount_received ?: $intent->amount;
        $expectedCents = (int) round($expectedAmount * 100);
        if ($paidCents !== $expectedCents) {
            return ['ok' => false, 'message' => 'El monto cobrado no coincide con el envío.'];
        }

        return [
            'ok' => true,
            'amount' => $paidCents / 100,
            'charge_id' => is_string($intent->latest_charge) ? $intent->latest_charge : $intent->latest_charge?->id,
            'payment_method_id' => is_string($intent->payment_method) ? $intent->payment_method : $intent->payment_method?->id,
        ];
    }
}
