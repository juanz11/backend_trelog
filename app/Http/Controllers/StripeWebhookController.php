<?php

namespace App\Http\Controllers;

use App\Models\Shipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Webhook;
use Stripe\Exception\SignatureVerificationException;

class StripeWebhookController extends Controller
{
    /**
     * Eventos de Stripe. El flujo principal confirma el pago de forma
     * síncrona al crear el envío; este webhook cubre eventos async
     * (reembolsos, disputas, pagos que confirman después).
     */
    public function handle(Request $request): JsonResponse
    {
        $secret = config('services.stripe.webhook_secret');
        $payload = $request->getContent();

        try {
            $event = $secret
                ? Webhook::constructEvent($payload, $request->header('Stripe-Signature', ''), $secret)
                : json_decode($payload, true); // sin secret configurado: solo dev
        } catch (SignatureVerificationException) {
            return response()->json(['message' => 'Firma inválida'], 400);
        } catch (\Throwable) {
            return response()->json(['message' => 'Payload inválido'], 400);
        }

        $object = $event['data']['object'] ?? [];
        $intentId = $object['payment_intent'] ?? $object['id'] ?? null;
        if (! $intentId || ! str_starts_with((string) $intentId, 'pi_')) {
            return response()->json(['received' => true]);
        }

        $shipment = Shipment::where('payment_intent_id', $intentId)->first();
        if (! $shipment) {
            return response()->json(['received' => true]);
        }

        match ($event['type'] ?? '') {
            'payment_intent.succeeded' => $shipment->forceFill([
                'payment_status' => 'paid',
                'paid_at' => $shipment->paid_at ?? now(),
            ])->save(),
            'payment_intent.payment_failed', 'charge.refunded' => $shipment->forceFill([
                'payment_status' => str_contains($event['type'] ?? '', 'refund') ? 'refunded' : 'failed',
            ])->save(),
            default => null,
        };

        return response()->json(['received' => true]);
    }
}
