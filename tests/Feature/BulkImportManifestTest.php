<?php

namespace Tests\Feature;

use App\Mail\BulkImportSummaryMail;
use App\Mail\ShipmentStatusMail;
use App\Models\BulkImport;
use App\Models\Permission;
use App\Models\Shipment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BulkImportManifestTest extends TestCase
{
    use RefreshDatabase;

    private User $ops;
    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['manifests.view', 'manifests.manage', 'dispatch.manage'] as $name) {
            Permission::firstOrCreate(['name' => $name], [
                'display_name' => $name, 'description' => $name, 'module' => 'manifests',
            ]);
        }
        $this->ops = User::factory()->create();
        $this->ops->givePermissionTo(['manifests.view', 'manifests.manage', 'dispatch.manage']);
        $this->client = User::factory()->create();
        $company = \App\Models\Company::create(['name' => 'Corp SRL', 'owner_user_id' => $this->client->id, 'status' => 'active']);
        \App\Models\CompanyMember::create(['company_id' => $company->id, 'user_id' => $this->client->id, 'role' => 'executive', 'status' => 'active']);
    }

    private function shipment(?int $batchId, string $tracking): Shipment
    {
        return Shipment::forceCreate([
            'user_id' => $this->client->id,
            'tracking_number' => $tracking,
            'origin' => 'Santo Domingo, DO',
            'destination' => 'Santiago, DO',
            'status' => 'pending',
            'bulk_import_id' => $batchId,
        ]);
    }

    private function batch(int $rows): BulkImport
    {
        $b = BulkImport::create(['user_id' => $this->client->id, 'filename' => 'corp.xlsx', 'total_rows' => $rows, 'status' => 'done']);
        for ($i = 1; $i <= $rows; $i++) {
            $this->shipment($b->id, "MAS-{$b->id}-{$i}");
        }

        return $b;
    }

    public function test_crea_manifiesto_masivo_con_envios_pendientes_del_lote(): void
    {
        $b = $this->batch(5);
        Sanctum::actingAs($this->ops);

        $m = $this->postJson("/api/bulk-imports/{$b->id}/manifest")->assertCreated()->json();
        $this->assertSame('masivo', $m['tipo']);
        $this->assertSame($b->id, $m['cargaMasiva']['id']);
        $this->assertCount(5, $m['detalles']);
        $this->assertStringStartsWith('MAS-L', $m['codigo']);

        // Ya no quedan pendientes en el lote.
        $this->postJson("/api/bulk-imports/{$b->id}/manifest")->assertStatus(422);

        $list = $this->getJson('/api/bulk-imports')->assertOk()->json();
        $this->assertSame($m['codigo'], $list[0]['manifests'][0]['code']);
        $this->assertSame($m['codigo'], $list[0]['shipments'][0]['manifest_code']);
    }

    public function test_permite_dividir_el_lote_en_varios_manifiestos(): void
    {
        $b = $this->batch(4);
        $ids = $b->shipments()->orderBy('id')->pluck('id');
        Sanctum::actingAs($this->ops);

        $m1 = $this->postJson("/api/bulk-imports/{$b->id}/manifest", ['shipment_ids' => $ids->take(2)->all()])->assertCreated()->json();
        $m2 = $this->postJson("/api/bulk-imports/{$b->id}/manifest")->assertCreated()->json();
        $this->assertCount(2, $m1['detalles']);
        $this->assertCount(2, $m2['detalles']);
        $this->assertNotSame($m1['codigo'], $m2['codigo']);
    }

    public function test_no_mezcla_envios_locales_con_masivos(): void
    {
        $b = $this->batch(1);
        $this->shipment(null, 'LOCAL-1');
        Sanctum::actingAs($this->ops);

        $this->postJson('/api/manifests', ['stops' => [
            ['tracking_code' => 'LOCAL-1'],
            ['tracking_code' => "MAS-{$b->id}-1"],
        ]])->assertStatus(422);

        $local = $this->postJson('/api/manifests', ['stops' => [['tracking_code' => 'LOCAL-1']]])->assertCreated()->json();
        $this->assertSame('local', $local['tipo']);

        $manual = $this->postJson('/api/manifests', ['stops' => [['tracking_code' => "MAS-{$b->id}-1"]]])->assertCreated()->json();
        $this->assertSame('masivo', $manual['tipo']);
    }

    public function test_solo_operaciones_puede_crear_manifiesto_masivo(): void
    {
        $b = $this->batch(1);
        Sanctum::actingAs($this->client);
        $this->postJson("/api/bulk-imports/{$b->id}/manifest")->assertForbidden();
    }

    public function test_carga_masiva_envia_un_solo_correo_con_el_listado(): void
    {
        Mail::fake();
        $b = BulkImport::create(['user_id' => $this->client->id, 'filename' => 'corp.xlsx', 'total_rows' => 3, 'status' => 'processing']);
        for ($i = 1; $i <= 3; $i++) {
            $this->shipment($b->id, "MAS-{$b->id}-{$i}");
        }
        Mail::assertNotSent(ShipmentStatusMail::class);

        Sanctum::actingAs($this->client);
        $this->patchJson("/api/bulk-imports/{$b->id}", ['failed_count' => 0])->assertOk();
        $this->patchJson("/api/bulk-imports/{$b->id}", ['failed_count' => 0])->assertOk();

        Mail::assertSent(BulkImportSummaryMail::class, 1);
        Mail::assertSent(BulkImportSummaryMail::class, fn ($m) => $m->hasTo($this->client->email) && count($m->attachments()) === 1);
        Mail::assertNotSent(ShipmentStatusMail::class);
    }

    public function test_envio_local_sigue_enviando_su_correo(): void
    {
        Mail::fake();
        $this->shipment(null, 'LOCAL-9');
        Mail::assertSent(ShipmentStatusMail::class, fn ($m) => $m->event === 'confirmed');
    }

    public function test_ruta_directa_se_guarda_y_el_hub_la_rechaza(): void
    {
        $b = $this->batch(2);
        Sanctum::actingAs($this->ops);

        $m = $this->postJson("/api/bulk-imports/{$b->id}/manifest", ['ruta' => 'directo'])->assertCreated()->json();
        $this->assertSame('directo', $m['ruta']);

        $local = $this->shipment(null, 'LOC-HUB-1');
        $h = $this->postJson('/api/manifests', ['stops' => [['tracking_code' => $local->tracking_number, 'shipment_id' => $local->id]]])
            ->assertCreated()->json();
        $this->assertSame('hub', $h['ruta']);

        $this->postJson('/api/manifests', ['ruta' => 'avion', 'stops' => [['tracking_code' => 'X-1']]])->assertStatus(422);

        $this->expectException(\App\Exceptions\ManifestException::class);
        app(\App\Services\HubManifestService::class)->receive(\App\Models\Manifest::findOrFail($m['id']));
    }

    public function test_aviso_operations_cuenta_envios_sin_manifiesto(): void
    {
        $this->batch(3);
        $local = $this->shipment(null, 'LOC-NEW-1');
        $this->shipment(null, 'LOC-NEW-2');
        Sanctum::actingAs($this->ops);

        $r = $this->getJson('/api/shipments/unmanifested-count')->assertOk()->json();
        $this->assertSame(5, $r['count']);
        $this->assertSame(2, $r['local']);
        $this->assertSame(3, $r['masivo']);

        $this->postJson('/api/manifests', ['stops' => [['tracking_code' => $local->tracking_number, 'shipment_id' => $local->id]]])->assertCreated();
        $this->assertSame(4, $this->getJson('/api/shipments/unmanifested-count')->json('count'));

        Sanctum::actingAs($this->client);
        $this->getJson('/api/shipments/unmanifested-count')->assertForbidden();
    }

    public function test_asignar_y_iniciar_ruta_actualizan_estados_de_envio(): void
    {
        Mail::fake();
        $b = $this->batch(3);
        Sanctum::actingAs($this->ops);
        $m = $this->postJson("/api/bulk-imports/{$b->id}/manifest")->assertCreated()->json();

        $driver = User::factory()->create();
        $profile = \App\Models\DriverProfile::create(['user_id' => $driver->id, 'status' => 'active']);
        $vehicle = \App\Models\Vehicle::create(['driver_profile_id' => $profile->id, 'brand' => 'Ford', 'model' => 'Transit', 'plate' => 'A-001']);

        $manifest = \App\Models\Manifest::findOrFail($m['id']);
        app(\App\Services\ManifestService::class)->assign($manifest, $driver->id, $vehicle->id);
        $this->assertSame(['in_transit'], Shipment::where('bulk_import_id', $b->id)->pluck('status')->unique()->values()->all());

        app(\App\Services\ManifestService::class)->startRoute($manifest->fresh());
        $this->assertSame(['out_for_delivery'], Shipment::where('bulk_import_id', $b->id)->pluck('status')->unique()->values()->all());
    }
}
