<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Stripe;
use Stripe\PaymentIntent;

class PaymentController extends Controller
{
    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    /**
     * Crea un PaymentIntent de Stripe para cobrar un envío con tarjeta.
     * El frontend confirma el pago con stripe.confirmCardPayment() y luego
     * crea el envío enviando el payment_intent_id; el backend lo verifica.
     */
    public function createIntent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0.5|max:100000',
            'currency' => 'nullable|string|size:3',
        ]);

        if (! config('services.stripe.secret')) {
            return response()->json(['message' => 'Pagos con tarjeta no configurados.'], 503);
        }

        $amountCents = (int) round($data['amount'] * 100);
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
        ]);
    }

    /**
     * Verifica que un PaymentIntent existe, fue cobrado (succeeded) y el
     * monto coincide con el del envío. Lo usa ShipmentController@store.
     */
    public static function verifiedCharge(string $intentId, float $expectedAmount): array
    {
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
            'charge_id' => is_string($intent->latest_charge) ? $intent->latest_charge : $intent->latest_charge?->id,
            'payment_method_id' => is_string($intent->payment_method) ? $intent->payment_method : $intent->payment_method?->id,
        ];
    }
}
