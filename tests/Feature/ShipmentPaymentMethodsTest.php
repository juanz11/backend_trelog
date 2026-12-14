<?php

namespace Tests\Feature;

use App\Models\LegalDocument;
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

    public function test_transferencia_y_paypal_crean_envio_con_monto_del_servidor(): void
    {
        Sanctum::actingAs($this->user);

        foreach (['transfer', 'paypal'] as $method) {
            $res = $this->postJson('/api/shipments', $this->payload($method))->assertCreated();
            $s = Shipment::findOrFail($res->json('id'));
            $this->assertSame($method, $s->payment_method);
            $this->assertSame('pending', $s->payment_status);
            $this->assertEqualsWithDelta($this->expectedAmount(), (float) $s->amount, 0.01);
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
}
