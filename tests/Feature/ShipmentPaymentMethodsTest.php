<?php

namespace Tests\Feature;

use App\Models\LegalDocument;
use App\Models\Permission;
use App\Models\PricingConfig;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ShipmentPaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private LegalDocument $doc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google_maps.key' => null]);
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([['lat' => '18.47', 'lon' => '-69.9']]),
            'router.project-osrm.org/*' => Http::response(['routes' => [['distance' => 10000]]]),
        ]);
        Role::firstOrCreate(['name' => 'customer'], ['display_name' => 'customer']);
        $this->user = User::factory()->create(['email_verified_at' => now(), 'phone_verified_at' => now()]);
        $this->user->assignRole('customer');
        $this->doc = LegalDocument::where('type', 'prohibited_items')->firstOrFail();
    }

    private function payload(string $method, array $extra = []): array
    {
        return array_merge([
            'prohibited_accepted' => true,
            'prohibited_document_id' => $this->doc->id,
            'sender_address' => 'Av. Churchill 10', 'sender_city' => 'Santo Domingo', 'sender_country' => 'DO',
            'recipient_address' => 'Calle 1', 'recipient_city' => 'Santiago', 'recipient_country' => 'DO',
            'service_type' => 'Terrestre',
            'delivery_mode' => 'standard',
            'amount' => 1,
            'payment_method' => $method,
            'packages' => [['type' => 'box', 'weight' => 2, 'weight_unit' => 'kg', 'pieces' => '1']],
        ], $extra);
    }

    private function expectedAmount(): float
    {
        $cfg = PricingConfig::current();
        $rate = $cfg->service_rates['Terrestre'];
        $perKm = (float) ($rate['per_km'] ?? 0) ?: (float) $cfg->per_km;

        return round($rate['base'] + 10 * $perKm + 2 * 2.20462 * $rate['per_lb'], 2);
    }

    public function test_transferencia_crea_envio_pendiente_y_paypal_exige_orden(): void
    {
        Sanctum::actingAs($this->user);

        $res = $this->postJson('/api/shipments', $this->payload('transfer', ['payment_bank' => 'Popular', 'payment_reference' => 'REF-1']))->assertCreated();
        $s = Shipment::findOrFail($res->json('id'));
        $this->assertSame('transfer', $s->payment_method);
        $this->assertSame('pending', $s->payment_status);
        $this->assertEqualsWithDelta($this->expectedAmount(), (float) $s->amount, 0.01);

        $this->postJson('/api/shipments', $this->payload('paypal'))->assertStatus(422)->assertJsonPath('code', 'payment_verification_failed');
        foreach (['affirm', 'klarna', 'apple_pay', 'google_pay'] as $method) {
            $this->postJson('/api/shipments', $this->payload($method))->assertStatus(422)->assertJsonValidationErrors('payment_method');
        }
    }

    public function test_usa_las_coordenadas_igual_que_la_cotizacion(): void
    {
        Sanctum::actingAs($this->user);
        $coords = ['origin_lat' => 18.48, 'origin_lng' => -69.93, 'dest_lat' => 19.45, 'dest_lng' => -70.69];

        $quote = $this->postJson('/api/pricing-config/quote', array_merge([
            'origin' => 'X', 'destination' => 'Y', 'service_type' => 'Terrestre', 'delivery_mode' => 'standard',
            'packages' => [['weight' => 2, 'weight_unit' => 'kg']],
        ], $coords));
        $res = $this->postJson('/api/shipments', $this->payload('transfer', $coords))->assertCreated();

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'nominatim'));
        if ($quote->status() === 200) {
            $this->assertEqualsWithDelta($quote->json('quote.amount'), (float) Shipment::findOrFail($res->json('id'))->amount, 0.01);
        }
    }

    public function test_tarjeta_sin_stripe_configurado_responde_503_sin_error_fatal(): void
    {
        config(['services.stripe.secret' => null]);
        Sanctum::actingAs($this->user);

        $this->postJson('/api/payments/intent', ['amount' => 10])->assertStatus(503)
            ->assertJsonPath('message', 'Los pagos con tarjeta no están disponibles en este momento. Usa otro método de pago.');

        $this->postJson('/api/shipments', $this->payload('card', ['payment_intent_id' => 'pi_x']))
            ->assertStatus(422)->assertJsonPath('code', 'payment_verification_failed');
        $this->assertSame(0, Shipment::count());
    }

    public function test_contrato_empresarial_crea_envio_sin_pago(): void
    {
        Role::firstOrCreate(['name' => 'executive_client'], ['display_name' => 'executive_client']);
        $exec = User::factory()->create(['email_verified_at' => now(), 'phone_verified_at' => now()]);
        $exec->assignRole('executive_client');
        $company = \App\Models\Company::create(['name' => 'Corp SRL', 'owner_user_id' => $exec->id, 'status' => 'active']);
        \App\Models\CompanyMember::create(['company_id' => $company->id, 'user_id' => $exec->id, 'role' => 'executive', 'status' => 'active']);
        \App\Models\Contract::create([
            'company_id' => $company->id, 'code' => 'CT-1', 'name' => 'Contrato', 'shipment_quota' => 10,
            'rate_per_shipment' => 5, 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'status' => 'active',
        ]);
        Sanctum::actingAs($exec);

        $res = $this->postJson('/api/shipments', $this->payload('contract'))->assertCreated();
        $s = Shipment::findOrFail($res->json('id'));
        $this->assertSame('contract', $s->payment_method);
        $this->assertSame('contract', $s->payment_status);
    }

    private function financeUser(): User
    {
        foreach (['finance.view', 'finance.edit'] as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'], ['display_name' => $name, 'description' => $name, 'module' => 'finance']);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $fin = User::factory()->create();
        $fin->givePermissionTo(['finance.view', 'finance.edit']);

        return $fin;
    }

    private function manualShipment(string $method = 'transfer', string $status = 'pending'): Shipment
    {
        Sanctum::actingAs($this->user);
        $id = $this->postJson('/api/shipments', $this->payload('transfer', ['payment_bank' => 'Popular', 'payment_reference' => 'REF-9']))
            ->assertCreated()->json('id');
        $s = Shipment::findOrFail($id);
        $s->forceFill(['payment_method' => $method, 'payment_status' => $status])->save();

        return $s;
    }

    public function test_finanzas_confirma_transferencia_pendiente(): void
    {
        $s = $this->manualShipment();
        $fin = $this->financeUser();
        Sanctum::actingAs($fin);

        $this->getJson('/api/finance/client-payments')->assertOk()
            ->assertJsonPath('pending.0.id', $s->id)
            ->assertJsonPath('pending.0.reference', 'REF-9');

        $this->postJson("/api/finance/shipments/{$s->id}/payment", ['action' => 'confirm'])->assertOk();
        $s->refresh();
        $this->assertSame('paid', $s->payment_status);
        $this->assertNotNull($s->paid_at);
        $this->assertSame($fin->id, $s->payment_reviewed_by);

        $this->getJson('/api/finance/client-payments')->assertOk()
            ->assertJsonCount(0, 'pending')
            ->assertJsonPath('reviewed.0.payment_status', 'paid');

        $this->postJson("/api/finance/shipments/{$s->id}/payment", ['action' => 'confirm'])->assertStatus(422);
    }

    public function test_finanzas_rechaza_pago_con_motivo_obligatorio(): void
    {
        $s = $this->manualShipment('paypal');
        Sanctum::actingAs($this->financeUser());

        $this->postJson("/api/finance/shipments/{$s->id}/payment", ['action' => 'reject'])->assertStatus(422);
        $this->postJson("/api/finance/shipments/{$s->id}/payment", ['action' => 'reject', 'note' => 'No llegó la transferencia'])->assertOk();
        $s->refresh();
        $this->assertSame('rejected', $s->payment_status);
        $this->assertNull($s->paid_at);
        $this->assertSame('No llegó la transferencia', $s->payment_review_note);
    }

    public function test_no_se_revisa_tarjeta_ni_sin_permiso(): void
    {
        $card = $this->manualShipment('card', 'paid');
        $pending = $this->manualShipment();

        Sanctum::actingAs($this->user);
        $this->postJson("/api/finance/shipments/{$pending->id}/payment", ['action' => 'confirm'])->assertForbidden();

        Sanctum::actingAs($this->financeUser());
        $this->postJson("/api/finance/shipments/{$card->id}/payment", ['action' => 'confirm'])->assertStatus(422);
    }

    private function fakePayPal(string $customId, float $orderAmount, string $status = 'APPROVED'): void
    {
        config(['services.paypal.client_id' => 'cid', 'services.paypal.secret' => 'sec', 'services.paypal.mode' => 'sandbox']);
        $unit = ['custom_id' => $customId, 'amount' => ['currency_code' => 'USD', 'value' => number_format($orderAmount, 2, '.', '')]];
        $captured = ['id' => 'ORDER-1', 'status' => 'COMPLETED', 'purchase_units' => [$unit + ['payments' => ['captures' => [
            ['id' => 'CAP-1', 'status' => 'COMPLETED', 'amount' => $unit['amount']],
        ]]]]];
        Http::fake([
            'api-m.sandbox.paypal.com/v1/oauth2/token' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'api-m.sandbox.paypal.com/v2/checkout/orders/ORDER-1/capture' => Http::response($captured, 201),
            'api-m.sandbox.paypal.com/v2/checkout/orders/ORDER-1' => Http::response($status === 'COMPLETED' ? $captured : ['id' => 'ORDER-1', 'status' => $status, 'purchase_units' => [$unit]]),
            'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response(['id' => 'ORDER-1', 'status' => 'CREATED'], 201),
        ]);
    }

    public function test_paypal_crea_orden_con_monto_del_servidor(): void
    {
        Sanctum::actingAs($this->user);
        $this->fakePayPal((string) $this->user->id, 0);

        $this->postJson('/api/payments/paypal/order', [
            'amount' => 1, 'origin' => 'Av. Churchill 10, Santo Domingo, DO', 'destination' => 'Calle 1, Santiago, DO',
            'service_type' => 'Terrestre', 'delivery_mode' => 'standard',
            'packages' => [['weight' => 2, 'weight_unit' => 'kg']],
        ])->assertOk()->assertJsonPath('order_id', 'ORDER-1');

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/v2/checkout/orders')
            && $r['purchase_units'][0]['custom_id'] === (string) $this->user->id
            && $r['purchase_units'][0]['amount']['value'] === number_format($this->expectedAmount(), 2, '.', ''));
    }

    public function test_paypal_captura_y_crea_envio_pagado_una_sola_vez(): void
    {
        Sanctum::actingAs($this->user);
        $this->fakePayPal((string) $this->user->id, $this->expectedAmount());

        $res = $this->postJson('/api/shipments', $this->payload('paypal', ['paypal_order_id' => 'ORDER-1']))->assertCreated();
        $s = Shipment::findOrFail($res->json('id'));
        $this->assertSame('paid', $s->payment_status);
        $this->assertSame('ORDER-1', $s->payment_method_id);
        $this->assertSame('CAP-1', $s->payment_charge_id);
        $this->assertNotNull($s->paid_at);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/ORDER-1/capture'));

        $this->postJson('/api/shipments', $this->payload('paypal', ['paypal_order_id' => 'ORDER-1']))
            ->assertStatus(422)->assertJsonPath('message', 'Este pago de PayPal ya se usó en otro envío.');
    }

    public function test_paypal_no_captura_si_el_monto_no_coincide(): void
    {
        Sanctum::actingAs($this->user);

        $this->fakePayPal((string) $this->user->id, $this->expectedAmount() - 1);
        $this->postJson('/api/shipments', $this->payload('paypal', ['paypal_order_id' => 'ORDER-1']))
            ->assertStatus(422)->assertJsonPath('message', 'El monto de PayPal no coincide con el envío. Vuelve a pagar.');

        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/capture'));
        $this->assertSame(0, Shipment::where('payment_method', 'paypal')->count());
    }

    public function test_paypal_rechaza_orden_de_otro_usuario(): void
    {
        Sanctum::actingAs($this->user);
        $this->fakePayPal('999999', $this->expectedAmount());

        $this->postJson('/api/shipments', $this->payload('paypal', ['paypal_order_id' => 'ORDER-1']))
            ->assertStatus(422)->assertJsonPath('message', 'La orden de PayPal no pertenece a este usuario.');
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/capture'));
    }

    public function test_paypal_sin_configurar_responde_503(): void
    {
        Sanctum::actingAs($this->user);
        config(['services.paypal.client_id' => null, 'services.paypal.secret' => null]);

        $this->postJson('/api/payments/paypal/order', ['amount' => 10])->assertStatus(503);
    }

    public function test_envio_con_pago_rechazado_no_se_cuenta_ni_se_manifiesta(): void
    {
        $ops = User::factory()->create();
        foreach (['manifests.view', 'manifests.manage'] as $name) {
            Permission::firstOrCreate(['name' => $name], ['display_name' => $name, 'description' => $name, 'module' => 'manifests']);
        }
        $ops->givePermissionTo(['manifests.view', 'manifests.manage']);

        $rejected = Shipment::create([
            'user_id' => $this->user->id,
            'tracking_number' => 'TR3-PAY-REJ',
            'origin' => 'Santo Domingo',
            'destination' => 'Santiago',
            'status' => 'pending',
            'payment_method' => 'transfer',
            'payment_status' => 'rejected',
        ]);

        Sanctum::actingAs($ops);
        $this->getJson('/api/shipments/unmanifested-count')
            ->assertOk()
            ->assertJsonPath('count', 0);

        $this->postJson('/api/manifests', [
            'stops' => [['tracking_code' => $rejected->tracking_number, 'shipment_id' => $rejected->id]],
        ])->assertStatus(422);
    }
}
