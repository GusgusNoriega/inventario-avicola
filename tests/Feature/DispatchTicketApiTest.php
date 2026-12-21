<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Pesada;
use App\Models\Role;
use App\Models\TicketDespacho;
use App\Models\TipoJava;
use App\Models\TipoPollo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DispatchTicketApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $branchId;

    private int $warehouseId;

    private int $clientId;

    private int $providerId;

    private int $providerVehicleId;

    private int $vehicleId;

    private int $deliveryVehicleId;

    private int $deliveryDriverId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $permissions = collect([
            ['DESPACHOS_VER', 'Ver despachos'],
            ['DESPACHOS_CREAR', 'Crear despachos'],
            ['TERCEROS_GESTIONAR', 'Gestionar terceros'],
            ['PRECIOS_GESTIONAR', 'Gestionar precios'],
        ])->map(fn (array $permission) => Permission::query()->create([
            'codigo' => $permission[0],
            'descripcion' => $permission[1],
        ]));
        $role = Role::query()->create([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'OPERADOR',
            'nombre' => 'Operador',
        ]);
        $role->permissions()->attach($permissions);
        $this->user->roles()->attach($role);

        collect([
            [TipoPollo::CHICKEN_LIVE, 'Pollo vivo'],
            [TipoPollo::CHICKEN_DRESSED, 'Pollo pelado'],
            [TipoPollo::CHICKEN_PROCESSED, 'Pollo beneficiado'],
        ])->each(fn (array $type) => DB::table('tipos_pollo')->insert([
            'codigo' => $type[0],
            'nombre' => $type[1],
            'permite_despacho' => true,
            'estado' => TipoPollo::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        collect([
            ['JAVA_700', 'Java 7.00 kg', 7],
            ['JAVA_690', 'Java 6.90 kg', 6.9],
        ])->each(fn (array $type) => DB::table('tipos_java')->insert([
            'codigo' => $type[0],
            'nombre' => $type[1],
            'peso_kg' => $type[2],
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        $this->branchId = DB::table('sucursales')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'PRINCIPAL',
            'nombre' => 'Sucursal principal',
            'zona_horaria' => 'America/Lima',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->user->update(['sucursal_id' => $this->branchId]);
        $this->warehouseId = DB::table('almacenes')->insertGetId([
            'sucursal_id' => $this->branchId,
            'codigo' => 'ALMACEN_1',
            'nombre' => 'Almacén principal',
            'permite_stock_negativo' => false,
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Sanctum::actingAs($this->user, ['api']);

        $this->clientId = $this->postJson('/api/v1/clientes', $this->partyPayload(
            'Cliente destino',
            '20111111111',
            [8.5, 9.5, 10.5]
        ))->assertCreated()->json('data.id');
        $this->providerId = $this->postJson('/api/v1/proveedores', $this->partyPayload(
            'Proveedor origen',
            '20222222222',
            [7.5, 8.5, 9.5]
        ))->assertCreated()->json('data.id');
        $originVehicleId = $this->postJson('/api/v1/camiones', [
            'placa' => 'ABC-123',
        ])->assertCreated()->json('data.id');
        $vehicle = $this->postJson(
            "/api/v1/proveedores/{$this->providerId}/vehiculos",
            ['vehiculo_id' => $originVehicleId]
        )->assertCreated()->json('data');
        $this->providerVehicleId = $vehicle['id'];
        $this->vehicleId = $vehicle['vehicle_id'];
        $this->deliveryVehicleId = $this->postJson('/api/v1/camiones', [
            'placa' => 'ENT-001',
            'marca' => 'Hino',
            'modelo' => '300',
        ])->assertCreated()->json('data.id');
        $this->deliveryDriverId = $this->postJson('/api/v1/choferes', [
            'nombre_completo' => 'Chofer de reparto',
            'tipo_documento' => 'CC',
            'numero_documento' => '10990001',
            'telefono' => '3001234567',
        ])->assertCreated()->json('data.id');
        $this->configureJourney();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_ticket_and_all_weighings_are_registered_in_one_transaction(): void
    {
        $payload = $this->ticketPayload();
        $localNow = now('America/Lima');
        $operatingDate = $localNow->format('H:i:s') >= '21:00:00'
            ? $localNow->copy()->addDay()
            : $localNow;

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('pesadas', 0);

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('already_registered', false)
            ->assertJsonPath('data.code', 'T-'.$operatingDate->format('Ymd').'-001')
            ->assertJsonPath('data.ticket_title', 'DISTRIBUIDORA DIEGO ALBERTO')
            ->assertJsonPath('data.status', 'CERRADO')
            ->assertJsonPath('data.destination.id', $this->clientId)
            ->assertJsonPath('data.delivery.vehicle.id', $this->deliveryVehicleId)
            ->assertJsonPath('data.delivery.vehicle.plate', 'ENT-001')
            ->assertJsonPath('data.delivery.driver.id', $this->deliveryDriverId)
            ->assertJsonPath('data.delivery.driver.name', 'CHOFER DE REPARTO')
            ->assertJsonPath('data.weighing_count', 2)
            ->assertJsonMissingPath('data.prices');

        $this->assertDatabaseCount('jornadas_operativas', 1);
        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseHas('tickets_despacho', [
            'vehiculo_entrega_id' => $this->deliveryVehicleId,
            'conductor_entrega_id' => $this->deliveryDriverId,
        ]);
        $this->assertDatabaseCount('ticket_precios', 2);
        $this->assertDatabaseHas('ticket_precios', [
            'precio_kg' => 8.5,
            'origen_precio' => 'CLIENTE',
        ]);
        $this->assertDatabaseCount('pesadas', 2);
        $this->assertDatabaseHas('movimientos_javas', [
            'cliente_id' => $this->clientId,
            'tipo' => 'DESPACHO',
            'cantidad' => 3,
            'cantidad_bandejas' => 0,
            'vehiculo_id' => $this->deliveryVehicleId,
            'conductor_id' => $this->deliveryDriverId,
        ]);
        $this->assertDatabaseHas('pesadas', [
            'numero' => 1,
            'proveedor_origen_id' => $this->providerId,
            'vehiculo_id' => $this->vehicleId,
            'placa_snapshot' => 'ABC-123',
            'sexo' => Pesada::SEX_MALE,
            'cantidad_aves' => 20,
            'tara_total_kg' => 14,
            'peso_neto_kg' => 16,
        ]);
        $this->assertDatabaseHas('pesadas', [
            'numero' => 2,
            'almacen_origen_id' => $this->warehouseId,
            'sexo' => Pesada::SEX_FEMALE,
            'cantidad_aves' => 12,
            'tara_total_kg' => 6.9,
            'peso_neto_kg' => 13.1,
        ]);

        $physicalReadingId = DB::table('pesadas')->where('numero', 1)->value('lectura_balanza_id');
        $this->assertNotNull($physicalReadingId);
        $this->assertDatabaseHas('lecturas_balanza', [
            'id' => $physicalReadingId,
            'peso_kg' => 30,
            'trama_cruda' => null,
            'modo_conexion' => null,
            'dispositivo' => null,
            'capturada_por' => $this->user->id,
        ]);
        $this->assertDatabaseHas('balanzas', [
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_1',
        ]);
        $this->assertDatabaseHas('pesadas', [
            'numero' => 1,
            'lectura_balanza_id' => $physicalReadingId,
            'origen_peso' => 'BALANZA',
        ]);
        $this->assertDatabaseHas('pesadas', [
            'numero' => 2,
            'lectura_balanza_id' => null,
            'origen_peso' => 'MANUAL',
        ]);
        $this->assertDatabaseCount('lecturas_balanza', 1);
    }

    public function test_wholesale_scale_reading_metadata_is_normalized_audited_and_linked(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'] = [$payload['weighings'][0]];
        $payload['weighings'][0]['scale_reading'] = [
            'raw_frame' => 'US,GS,+00030.000kg',
            'connection_mode' => 'serial',
            'device_name' => '  COM9  ',
            'captured_at' => '2026-07-22T11:45:12-05:00',
        ];

        $ticketId = $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->json('data.id');

        $reading = DB::table('lecturas_balanza')
            ->join('balanzas', 'balanzas.id', '=', 'lecturas_balanza.balanza_id')
            ->where('balanzas.codigo', 'BALANZA_1')
            ->select('lecturas_balanza.*')
            ->sole();
        $this->assertSame('US,GS,+00030.000kg', $reading->trama_cruda);
        $this->assertSame('SERIAL', $reading->modo_conexion);
        $this->assertSame('COM9', $reading->dispositivo);
        $this->assertSame($this->user->id, (int) $reading->capturada_por);
        $this->assertDatabaseHas('pesadas', [
            'ticket_id' => $ticketId,
            'lectura_balanza_id' => $reading->id,
            'origen_peso' => 'BALANZA',
        ]);
    }

    public function test_dispatch_rejects_invalid_scale_reading_metadata(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'][0]['scale_reading'] = [
            'connection_mode' => 'WIFI',
        ];

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.scale_reading.connection_mode');

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('lecturas_balanza', 0);
    }

    public function test_weighing_without_cages_uses_no_tare_and_keeps_the_entered_bird_count(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'] = [$payload['weighings'][0]];
        $payload['weighings'][0]['birds_per_cage'] = 15;
        $payload['weighings'][0]['cage_count'] = 0;
        $payload['weighings'][0]['read_weight_kg'] = 30;
        $payload['weighings'][0]['gross_weight_kg'] = 30;

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated();

        $this->assertDatabaseHas('pesadas', [
            'cantidad_javas' => 0,
            'cantidad_aves' => 15,
            'tara_total_kg' => 0,
            'peso_bruto_kg' => 30,
            'peso_neto_kg' => 30,
        ]);
    }

    public function test_weighing_rejects_a_negative_cage_count(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'][0]['cage_count'] = -1;

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.cage_count');

        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_weighing_rejects_an_invalid_chicken_sex(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'][0]['chicken_sex'] = 'OTRO';

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.chicken_sex');

        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_invalid_weighing_rolls_back_ticket_and_every_weighing(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'][1]['origin'] = [
            'type' => 'PROVEEDOR',
            'provider_id' => $this->providerId,
            'provider_vehicle_id' => $this->providerVehicleId,
            'vehicle_id' => $this->vehicleId,
            'plate' => 'ZZZ-999',
        ];

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.1.origin.plate');

        $this->assertDatabaseCount('jornadas_operativas', 0);
        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('ticket_precios', 0);
        $this->assertDatabaseCount('pesadas', 0);
        $this->assertDatabaseCount('lecturas_balanza', 0);
    }

    public function test_published_journey_rejects_a_truck_that_was_not_selected(): void
    {
        DB::table('programacion_recepcion_detalles')
            ->where('proveedor_vehiculo_id', $this->providerVehicleId)
            ->update(['estado' => 'CANCELADA']);

        $this->postJson('/api/v1/operacion/tickets', $this->ticketPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.origin.provider_vehicle_id');

        $this->assertDatabaseCount('jornadas_operativas', 0);
        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_published_journey_rejects_a_withdrawn_provider_vehicle_assignment(): void
    {
        DB::table('proveedor_vehiculos')
            ->where('id', $this->providerVehicleId)
            ->update([
                'estado' => 'INACTIVO',
                'vigente_hasta' => today(),
                'updated_at' => now(),
            ]);

        $this->postJson('/api/v1/operacion/tickets', $this->ticketPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.origin.plate');

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_unconfigured_journey_rejects_weighings_without_creating_operational_records(): void
    {
        DB::table('programaciones_recepcion')->delete();

        $this->postJson('/api/v1/operacion/tickets', $this->ticketPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('journey');

        $this->assertDatabaseCount('jornadas_operativas', 0);
        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_dispatch_weighing_requires_an_origin(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'][0]['origin'] = null;

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.origin.type');

        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_warehouse_origin_must_be_selected_in_the_journey(): void
    {
        DB::table('programacion_recepcion_almacenes')->delete();

        $this->postJson('/api/v1/operacion/tickets', $this->ticketPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.1.origin.warehouse_id');

        $this->assertDatabaseCount('jornadas_operativas', 0);
        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_return_cannot_reuse_a_draft_with_another_client_or_different_weighings(): void
    {
        $url = '/api/v1/operacion/tickets';
        $payload = $this->returnTicketPayload();
        $row = array_replace($payload['weighings'][0], [
            'weight_source' => 'MANUAL', 'birds_per_cage' => 5,
            'gross_weight_kg' => 19.7, 'read_weight_kg' => 19.7,
        ]);
        $payload['weighings'] = [$row];
        $saved = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('data.weighings.0.net_weight_kg', 12.7)->json('data');
        $second = $this->postJson('/api/v1/clientes', $this->partyPayload(
            'Segundo cliente', '20333333333', [8.5, 9.5, 10.5]
        ))->assertCreated()->json('data.id');
        $other = $payload;
        $other['destination']['id'] = $second;
        $this->postJson($url, $other)->assertUnprocessable()->assertJsonValidationErrors('draft_id');
        $other['weighings'] = [];
        foreach ([68.5, 132.3, 131] as $i => $weight) {
            $other['weighings'][] = array_replace($row, [
                'local_id' => $i + 1, 'cage_count' => $i ? 5 : 3, 'birds_per_cage' => 6,
                'gross_weight_kg' => $weight, 'read_weight_kg' => $weight,
            ]);
        }
        $this->postJson($url, $other)->assertUnprocessable()->assertJsonValidationErrors('draft_id');
        $changed = $payload;
        $changed['weighings'][0]['gross_weight_kg'] = 29.7;
        $this->postJson($url, $changed)->assertUnprocessable()->assertJsonValidationErrors('draft_id');
        $this->assertDatabaseHas('auditoria_eventos', [
            'accion' => 'CONFLICTO_BORRADOR', 'entidad_id' => $payload['draft_id'],
        ]);
        $this->assertDatabaseCount('pesadas', 1);
        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.id', $saved['id']);
        $other['draft_id'] = (string) Str::uuid();
        $secondTicket = $this->postJson($url, $other)->assertCreated()->json('data');
        $this->assertNotSame($saved['code'], $secondTicket['code']);
        $this->assertEqualsWithDelta(240.8, array_sum(array_column($secondTicket['weighings'], 'net_weight_kg')), 0.001);
    }

    public function test_unexpected_tare_rolls_back_the_whole_dispatch(): void
    {
        $payload = $this->returnTicketPayload();
        $payload['weighings'][0]['expected_tare_kg'] = 7;
        $payload['weighings'][0]['expected_net_kg'] = 15;
        $payload['weighings'][1]['expected_tare_kg'] = 5;
        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('weighings.1.expected_tare_kg');
        $this->assertDatabaseCount('pesadas', 0);
        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseMissing('auditoria_eventos', ['accion' => 'REGISTRAR_DESPACHO']);
    }

    public function test_wholesale_weighing_numbers_are_integers_even_when_the_driver_returns_strings(): void
    {
        $pdo = DB::connection()->getPdo();
        $previous = $pdo->getAttribute(\PDO::ATTR_STRINGIFY_FETCHES);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);

        try {
            $url = '/api/v1/operacion/tickets';
            $payload = $this->ticketPayload();
            $saved = $this->postJson($url, $payload)->assertCreated()->json('data');
            $this->assertSame([1, 2], array_column($saved['weighings'], 'number'));
            $this->postJson($url.'/'.$saved['id'].'/impresion', ['draft_id' => $payload['draft_id']])
                ->assertOk()
                ->assertJsonPath('data.weighings.0.number', 1)
                ->assertJsonPath('data.weighings.1.number', 2);
        } finally {
            $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, $previous);
        }
    }

    public function test_wholesale_print_uses_saved_weights_and_blocks_subsequent_changes(): void
    {
        $url = '/api/v1/operacion/tickets';
        $payload = $this->returnTicketPayload();
        $saved = $this->postJson($url, $payload)->assertCreated()->json('data');
        $print = $url.'/'.$saved['id'].'/impresion';
        $reference = ['draft_id' => $payload['draft_id']];
        $this->postJson($print, ['draft_id' => (string) Str::uuid()])->assertNotFound();
        $this->postJson($print, $reference)->assertOk()
            ->assertJsonPath('data.destination.id', $this->clientId)
            ->assertJsonPath('data.weighings', $saved['weighings']);
        $this->assertDatabaseHas('auditoria_eventos', ['accion' => 'SOLICITAR_IMPRESION', 'entidad_id' => $saved['id']]);
        DB::table('pesadas')->where('ticket_id', $saved['id'])->update(['peso_neto_kg' => 999]);
        $this->postJson($print, $reference)->assertUnprocessable()->assertJsonValidationErrors('ticket');
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('draft_id');
        $this->assertDatabaseHas('auditoria_eventos', ['accion' => 'BLOQUEAR_IMPRESION', 'entidad_id' => $saved['id']]);
    }

    public function test_wholesale_print_and_reprint_only_expose_the_turkey_sale_in_a_mixed_ticket(): void
    {
        $this->user->roles()->firstOrFail()->permissions()->attach(
            Permission::query()->where('codigo', 'PESADAS_GESTIONAR')->firstOrFail()
        );
        $client = $this->partyPayload('Cliente destino', '20111111111', [8.5, 9.5, 10.5]);
        $client['precios'][TipoPollo::TURKEY] = 12.50;
        $this->putJson("/api/v1/clientes/{$this->clientId}", $client)->assertOk();

        $payload = $this->ticketPayload();
        $payload['weighings'][1] = [
            ...$payload['weighings'][1],
            'chicken_type_code' => TipoPollo::TURKEY,
            'cage_type_code' => TipoJava::TURKEY_CAGE_CODE,
            'read_weight_kg' => 20.01,
            'gross_weight_kg' => 20.01,
        ];
        $payload['weighings'][] = [...$payload['weighings'][1], 'local_id' => 3];
        $url = '/api/v1/operacion/tickets';
        $saved = $this->postJson($url, $payload)->assertCreated()->json('data');
        $ticketUrl = $url.'/'.$saved['id'];
        $this->assertDatabaseHas('comprobante_detalles', [
            'tipo_pollo_id' => TipoPollo::query()->where('codigo', TipoPollo::TURKEY)->value('id'),
            'subtotal' => 275.26,
        ]);

        $this->postJson($ticketUrl.'/impresion', ['draft_id' => $payload['draft_id']])
            ->assertOk()
            ->assertJsonMissingPath('data.weighings.0.price_kg')
            ->assertJsonMissingPath('data.weighings.0.amount')
            ->assertJsonPath('data.weighings.1.net_weight_kg', 11.01)
            ->assertJsonPath('data.weighings.1.price_kg', 12.5)
            ->assertJsonPath('data.weighings.1.amount', 137.63)
            ->assertJsonPath('data.weighings.2.amount', 137.63);

        $this->getJson($ticketUrl.'/pesadas')->assertOk()
            ->assertJsonPath('data.ticket.prices', [])
            ->assertJsonPath('data.ticket.summary.amount', null)
            ->assertJsonPath('data.ticket.weighings.0.price_kg', null)
            ->assertJsonPath('data.ticket.weighings.0.amount', null)
            ->assertJsonPath('data.ticket.weighings.1.price_kg', 12.5)
            ->assertJsonPath('data.ticket.weighings.1.amount', 137.63)
            ->assertJsonPath('data.ticket.weighings.2.amount', 137.63);
    }

    public function test_return_code_remains_reserved_after_changing_the_operating_day(): void
    {
        $url = '/api/v1/operacion/tickets';
        $saved = $this->postJson($url, $this->returnTicketPayload())->assertCreated()->json('data');
        DB::table('jornadas_operativas')->update(['fecha_operativa' => '2020-01-01']);
        $this->postJson($url, $this->returnTicketPayload())->assertCreated()
            ->assertJsonPath('data.code', substr($saved['code'], 0, -3).'002');
    }

    public function test_same_draft_id_is_idempotent(): void
    {
        $payload = $this->ticketPayload();

        $firstId = $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->json('data.id');
        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertOk()
            ->assertJsonPath('already_registered', true)
            ->assertJsonPath('data.id', $firstId);

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 2);
        $this->assertDatabaseCount('lecturas_balanza', 1);
    }

    public function test_wholesale_idempotency_rejects_a_uuid_used_by_retail(): void
    {
        $payload = $this->ticketPayload();

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated();
        DB::table('tickets_despacho')
            ->where('referencia_externa', $payload['draft_id'])
            ->update(['canal' => TicketDespacho::CHANNEL_RETAIL]);

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('draft_id');

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 2);
        $this->assertDatabaseCount('lecturas_balanza', 1);
    }

    public function test_wholesale_idempotency_rejects_a_uuid_from_another_branch(): void
    {
        $payload = $this->ticketPayload();

        $ticketId = $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->json('data.id');
        $otherBranchId = DB::table('sucursales')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'SECUNDARIA',
            'nombre' => 'Sucursal secundaria',
            'zona_horaria' => 'America/Lima',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $journeyId = DB::table('tickets_despacho')->where('id', $ticketId)->value('jornada_id');
        DB::table('jornadas_operativas')
            ->where('id', $journeyId)
            ->update(['sucursal_id' => $otherBranchId]);

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('draft_id');

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 2);
        $this->assertDatabaseCount('lecturas_balanza', 1);
    }

    public function test_warehouse_destination_does_not_freeze_sale_prices(): void
    {
        $this->createGeneralPrices();
        $payload = $this->ticketPayload();
        $payload['destination'] = [
            'type' => 'ALMACEN',
            'id' => $this->warehouseId,
        ];

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.destination.type', 'ALMACEN')
            ->assertJsonMissingPath('data.prices');

        $this->assertDatabaseCount('listas_precios', 3);
        $this->assertDatabaseCount('precios_historial', 9);
        $this->assertDatabaseCount('ticket_precios', 0);
    }

    public function test_wholesale_turkey_transfer_to_a_warehouse_prints_without_a_sale_price(): void
    {
        $payload = $this->ticketPayload();
        $payload['destination'] = ['type' => 'ALMACEN', 'id' => $this->warehouseId];
        $payload['weighings'] = [[
            ...$payload['weighings'][0],
            'chicken_type_code' => TipoPollo::TURKEY,
            'cage_type_code' => TipoJava::TURKEY_CAGE_CODE,
        ]];
        $url = '/api/v1/operacion/tickets';
        $id = $this->postJson($url, $payload)->assertCreated()->json('data.id');
        $this->postJson($url.'/'.$id.'/impresion', ['draft_id' => $payload['draft_id']])
            ->assertOk()
            ->assertJsonPath('data.weighings.0.chicken_type_code', TipoPollo::TURKEY)
            ->assertJsonPath('data.weighings.0.net_weight_kg', 12)
            ->assertJsonMissingPath('data.weighings.0.price_kg')
            ->assertJsonMissingPath('data.weighings.0.amount');
    }

    public function test_return_ticket_freezes_live_chicken_price_and_tracks_dead_condition(): void
    {
        $payload = $this->returnTicketPayload();
        $localNow = now('America/Lima');
        $operatingDate = $localNow->format('H:i:s') >= '21:00:00'
            ? $localNow->copy()->addDay()
            : $localNow;
        $liveTypeId = DB::table('tipos_pollo')
            ->where('codigo', TipoPollo::CHICKEN_LIVE)
            ->value('id');
        $deadTypeId = DB::table('tipos_pollo')
            ->where('codigo', TipoPollo::CHICKEN_DEAD)
            ->value('id');
        $livePriceHistoryId = DB::table('precios_historial')
            ->join('listas_precios', 'listas_precios.id', '=', 'precios_historial.lista_precio_id')
            ->where('listas_precios.tercero_id', $this->clientId)
            ->where('precios_historial.tipo_pollo_id', $liveTypeId)
            ->whereNull('precios_historial.vigente_hasta')
            ->value('precios_historial.id');

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.operation_type', TicketDespacho::OPERATION_RETURN)
            ->assertJsonPath('data.code', 'D-'.$operatingDate->format('Ymd').'-001')
            ->assertJsonPath('data.destination.type', 'CLIENTE')
            ->assertJsonPath('data.weighing_count', 2)
            ->assertJsonPath('data.weighings.1.chicken_condition', Pesada::CHICKEN_CONDITION_DEAD);

        $this->assertDatabaseHas('tickets_despacho', [
            'tipo_operacion' => TicketDespacho::OPERATION_RETURN,
            'cliente_destino_id' => $this->clientId,
            'almacen_destino_id' => null,
        ]);
        $this->assertDatabaseCount('ticket_precios', 2);
        $this->assertDatabaseHas('ticket_precios', [
            'tipo_pollo_id' => $liveTypeId,
            'precio_historial_id' => $livePriceHistoryId,
            'precio_kg' => 8.5,
            'origen_precio' => 'CLIENTE',
        ]);
        $this->assertDatabaseHas('ticket_precios', [
            'tipo_pollo_id' => $deadTypeId,
            'precio_historial_id' => $livePriceHistoryId,
            'precio_kg' => 8.5,
            'origen_precio' => 'CLIENTE',
        ]);
        $this->assertDatabaseCount('pesadas', 2);
        $this->assertDatabaseHas('pesadas', [
            'numero' => 1,
            'tipo_pollo_id' => $liveTypeId,
            'condicion_pollo' => Pesada::CHICKEN_CONDITION_LIVE,
            'proveedor_origen_id' => null,
            'almacen_origen_id' => null,
        ]);
        $this->assertDatabaseHas('pesadas', [
            'numero' => 2,
            'tipo_pollo_id' => $deadTypeId,
            'condicion_pollo' => Pesada::CHICKEN_CONDITION_DEAD,
            'cantidad_aves' => 15,
        ]);
    }

    public function test_client_without_specific_prices_uses_global_prices(): void
    {
        $this->createGeneralPrices();
        $clientWithoutPrices = $this->postJson('/api/v1/clientes', [
            'nombre_razon_social' => 'Cliente sin precio',
            'numero_documento' => '20333333333',
            'direccion' => 'Av. Sin precio 123',
        ])->assertCreated()->json('data.id');
        $payload = $this->ticketPayload();
        $payload['destination']['id'] = $clientWithoutPrices;

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.destination.id', $clientWithoutPrices);

        $this->assertDatabaseHas('ticket_precios', [
            'precio_kg' => 8.75,
            'origen_precio' => 'GENERAL',
        ]);
        $this->assertDatabaseHas('ticket_precios', [
            'precio_kg' => 9.75,
            'origen_precio' => 'GENERAL',
        ]);
    }

    public function test_client_price_update_revalues_only_tickets_from_the_current_journey(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-22 20:00:00', 'America/Lima'));
        $this->configureJourney();
        $previousTicketId = $this->postJson(
            '/api/v1/operacion/tickets',
            $this->ticketPayload()
        )->assertCreated()->json('data.id');

        Carbon::setTestNow(Carbon::parse('2026-06-22 22:00:00', 'America/Lima'));
        $this->configureJourney();
        $currentTicketId = $this->postJson(
            '/api/v1/operacion/tickets',
            $this->ticketPayload()
        )->assertCreated()->json('data.id');
        $currentReturnTicketId = $this->postJson(
            '/api/v1/operacion/tickets',
            $this->returnTicketPayload()
        )->assertCreated()->json('data.id');

        Carbon::setTestNow(Carbon::parse('2026-06-23 10:00:00', 'America/Lima'));
        $this->putJson("/api/v1/clientes/{$this->clientId}", $this->partyPayload(
            'Cliente destino',
            '20111111111',
            [9.25, 9.5, 10.5]
        ))->assertOk();

        $liveTypeId = DB::table('tipos_pollo')
            ->where('codigo', TipoPollo::CHICKEN_LIVE)
            ->value('id');
        $deadTypeId = DB::table('tipos_pollo')
            ->where('codigo', TipoPollo::CHICKEN_DEAD)
            ->value('id');
        $latestHistoryId = DB::table('precios_historial')
            ->join('listas_precios', 'listas_precios.id', '=', 'precios_historial.lista_precio_id')
            ->where('listas_precios.tercero_id', $this->clientId)
            ->where('precios_historial.tipo_pollo_id', $liveTypeId)
            ->whereNull('precios_historial.vigente_hasta')
            ->value('precios_historial.id');

        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $previousTicketId,
            'tipo_pollo_id' => $liveTypeId,
            'precio_kg' => 8.5,
        ]);
        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $currentTicketId,
            'tipo_pollo_id' => $liveTypeId,
            'precio_historial_id' => $latestHistoryId,
            'precio_kg' => 9.25,
            'origen_precio' => 'CLIENTE',
            'congelado_por' => $this->user->id,
        ]);
        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $currentReturnTicketId,
            'tipo_pollo_id' => $deadTypeId,
            'precio_historial_id' => $latestHistoryId,
            'precio_kg' => 9.25,
            'origen_precio' => 'CLIENTE',
            'congelado_por' => $this->user->id,
        ]);
        $this->assertDatabaseHas('auditoria_eventos', [
            'empresa_id' => $this->user->empresa_id,
            'usuario_id' => $this->user->id,
            'entidad' => 'ticket_precios',
            'accion' => 'REVALORIZAR_JORNADA',
        ]);
    }

    public function test_warehouse_ticket_does_not_require_general_sale_prices(): void
    {
        $payload = $this->ticketPayload();
        $payload['destination'] = [
            'type' => 'ALMACEN',
            'id' => $this->warehouseId,
        ];

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.destination.type', 'ALMACEN')
            ->assertJsonPath('data.destination.id', $this->warehouseId);

        $this->assertDatabaseCount('jornadas_operativas', 1);
        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('ticket_precios', 0);
        $this->assertDatabaseCount('pesadas', 2);
        $this->assertDatabaseHas('tickets_despacho', [
            'cliente_destino_id' => null,
            'almacen_destino_id' => $this->warehouseId,
        ]);
    }

    public function test_dispatch_ticket_payload_cannot_submit_prices(): void
    {
        $payload = $this->ticketPayload();
        $payload['general_prices'] = [
            TipoPollo::CHICKEN_LIVE => 1,
            TipoPollo::CHICKEN_DRESSED => 1,
        ];

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('general_prices');

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('ticket_precios', 0);
        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_operation_catalog_returns_database_warehouses_and_cage_types(): void
    {
        $response = $this->getJson('/api/v1/operacion/catalogo')
            ->assertOk()
            ->assertJsonPath('data.ticket_title', 'DISTRIBUIDORA DIEGO ALBERTO')
            ->assertJsonPath('data.branch.id', $this->branchId)
            ->assertJsonPath('data.warehouses.0.id', $this->warehouseId)
            ->assertJsonPath('data.warehouses.0.code', 'ALMACEN_1')
            ->assertJsonCount(4, 'data.cage_types')
            ->assertJsonPath('data.cage_types.0.code', TipoJava::TURKEY_CAGE_CODE)
            ->assertJsonPath('data.cage_types.0.weight_kg', 9)
            ->assertJsonPath('data.cage_types.1.code', 'JAVA_700')
            ->assertJsonPath('data.cage_types.1.weight_kg', 7)
            ->assertJsonPath('data.cage_types.2.code', 'JAVA_690')
            ->assertJsonPath('data.cage_types.2.weight_kg', 6.9)
            ->assertJsonPath('data.cage_types.3.code', 'JAVA_680')
            ->assertJsonPath('data.cage_types.3.name', 'Java 6.80 kg')
            ->assertJsonPath('data.cage_types.3.weight_kg', 6.8)
            ->assertJsonPath('data.delivery_drivers.0.id', $this->deliveryDriverId)
            ->assertJsonPath('data.delivery_drivers.0.name', 'CHOFER DE REPARTO')
            ->assertJsonMissingPath('data.general_prices');

        $this->assertEqualsCanonicalizing(
            [
                TipoPollo::CHICKEN_LIVE,
                TipoPollo::CHICKEN_DRESSED,
                TipoPollo::CHICKEN_PROCESSED,
                TipoPollo::TURKEY,
            ],
            collect($response->json('data.chicken_types'))->pluck('code')->all(),
        );
        $this->assertEmpty(array_intersect(
            TipoPollo::wholesaleTwoManualPriceCodes(),
            collect($response->json('data.chicken_types'))->pluck('code')->all(),
        ));

        $response->assertJsonFragment([
            'id' => $this->deliveryVehicleId,
            'plate' => 'ENT-001',
        ]);
    }

    public function test_java_680_weight_is_frozen_and_used_for_wholesale_tare_and_net_weight(): void
    {
        $payload = $this->ticketPayload();
        $payload['weighings'] = [[
            ...$payload['weighings'][0],
            'cage_type_code' => 'JAVA_680',
            'cage_count' => 2,
            'read_weight_kg' => 30,
            'gross_weight_kg' => 30,
        ]];

        $response = $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.weighing_count', 1);

        $java680Id = DB::table('tipos_java')
            ->where('codigo', 'JAVA_680')
            ->value('id');

        $this->assertNotNull($java680Id);
        $this->assertDatabaseHas('pesadas', [
            'ticket_id' => $response->json('data.id'),
            'tipo_java_id' => $java680Id,
            'cantidad_javas' => 2,
            'peso_java_kg_snapshot' => 6.8,
            'peso_bruto_kg' => 30,
            'tara_total_kg' => 13.6,
            'peso_neto_kg' => 16.4,
        ]);
    }

    public function test_dispatch_requires_an_active_company_truck_and_driver(): void
    {
        $payload = $this->ticketPayload();
        unset($payload['delivery']);

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'delivery',
                'delivery.vehicle_id',
                'delivery.driver_id',
            ]);

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_internal_client_dispatch_does_not_require_delivery_and_keeps_java_control(): void
    {
        DB::table('terceros')
            ->where('id', $this->clientId)
            ->update(['es_cliente_interno' => true]);

        $payload = $this->ticketPayload();
        unset($payload['delivery']);

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.destination.internal_client', true)
            ->assertJsonPath('data.delivery', null);

        $this->assertDatabaseHas('tickets_despacho', [
            'cliente_destino_id' => $this->clientId,
            'vehiculo_entrega_id' => null,
            'conductor_entrega_id' => null,
        ]);
        $this->assertDatabaseHas('movimientos_javas', [
            'cliente_id' => $this->clientId,
            'tipo' => 'DESPACHO',
            'cantidad' => 3,
            'vehiculo_id' => null,
            'conductor_id' => null,
        ]);
    }

    public function test_delivery_sent_for_internal_client_is_not_stored(): void
    {
        DB::table('terceros')
            ->where('id', $this->clientId)
            ->update(['es_cliente_interno' => true]);

        $this->postJson('/api/v1/operacion/tickets', $this->ticketPayload())
            ->assertCreated()
            ->assertJsonPath('data.delivery', null);

        $this->assertDatabaseHas('tickets_despacho', [
            'cliente_destino_id' => $this->clientId,
            'vehiculo_entrega_id' => null,
            'conductor_entrega_id' => null,
        ]);
    }

    public function test_weighing_time_is_stored_in_peru_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-26 12:00:00', 'America/Lima'));
        $this->configureJourney();

        $payload = $this->ticketPayload();
        $payload['weighings'][0]['weighed_at'] = '2026-06-26T10:15:30-05:00';
        $payload['weighings'][1]['weighed_at'] = '2026-06-26T10:16:30-05:00';

        $this->postJson('/api/v1/operacion/tickets', $payload)
            ->assertCreated();

        $this->assertDatabaseHas('pesadas', [
            'numero' => 1,
            'pesada_at' => '2026-06-26 10:15:30',
        ]);
        $this->assertDatabaseHas('pesadas', [
            'numero' => 2,
            'pesada_at' => '2026-06-26 10:16:30',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function ticketPayload(): array
    {
        $weighedAt = now('America/Lima')->subMinute()->toIso8601String();

        return [
            'draft_id' => (string) Str::uuid(),
            'delivery' => [
                'vehicle_id' => $this->deliveryVehicleId,
                'driver_id' => $this->deliveryDriverId,
            ],
            'destination' => [
                'type' => 'CLIENTE',
                'id' => $this->clientId,
            ],
            'weighings' => [
                [
                    'local_id' => 1,
                    'chicken_type_code' => TipoPollo::CHICKEN_LIVE,
                    'chicken_sex' => Pesada::SEX_MALE,
                    'cage_type_code' => 'JAVA_700',
                    'origin' => [
                        'type' => 'PROVEEDOR',
                        'provider_id' => $this->providerId,
                        'provider_vehicle_id' => $this->providerVehicleId,
                        'vehicle_id' => $this->vehicleId,
                        'plate' => 'ABC-123',
                    ],
                    'weight_source' => 'BALANZA_1',
                    'birds_per_cage' => 10,
                    'cage_count' => 2,
                    'read_weight_kg' => 30,
                    'gross_weight_kg' => 30,
                    'weighed_at' => $weighedAt,
                ],
                [
                    'local_id' => 2,
                    'chicken_type_code' => TipoPollo::CHICKEN_DRESSED,
                    'chicken_sex' => Pesada::SEX_FEMALE,
                    'cage_type_code' => 'JAVA_690',
                    'origin' => [
                        'type' => 'ALMACEN',
                        'warehouse_id' => $this->warehouseId,
                    ],
                    'weight_source' => 'MANUAL',
                    'birds_per_cage' => 12,
                    'cage_count' => 1,
                    'read_weight_kg' => 20,
                    'gross_weight_kg' => 20,
                    'weighed_at' => $weighedAt,
                ],
            ],
        ];
    }

    private function configureJourney(): void
    {
        $localNow = now('America/Lima');
        $operatingDate = $localNow->format('H:i:s') >= '21:00:00'
            ? $localNow->copy()->addDay()->format('Y-m-d')
            : $localNow->format('Y-m-d');
        $programId = DB::table('programaciones_recepcion')->insertGetId([
            'sucursal_id' => $this->branchId,
            'fecha_operativa' => $operatingDate,
            'estado' => 'PUBLICADA',
            'publicada_por' => $this->user->id,
            'publicada_at' => now(),
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('programacion_recepcion_detalles')->insert([
            'programacion_id' => $programId,
            'proveedor_vehiculo_id' => $this->providerVehicleId,
            'numero_visita' => 1,
            'orden_llegada' => 1,
            'estado' => 'PENDIENTE',
            'estado_actualizado_por' => $this->user->id,
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('programacion_recepcion_almacenes')->insert([
            'programacion_id' => $programId,
            'almacen_id' => $this->warehouseId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function returnTicketPayload(): array
    {
        $weighedAt = now('America/Lima')->subMinute()->toIso8601String();

        return [
            'draft_id' => (string) Str::uuid(),
            'operation_type' => TicketDespacho::OPERATION_RETURN,
            'destination' => [
                'type' => 'CLIENTE',
                'id' => $this->clientId,
            ],
            'weighings' => [
                [
                    'local_id' => 1,
                    'chicken_type_code' => TipoPollo::CHICKEN_LIVE,
                    'chicken_condition' => Pesada::CHICKEN_CONDITION_LIVE,
                    'chicken_sex' => Pesada::SEX_MALE,
                    'cage_type_code' => 'JAVA_700',
                    'weight_source' => 'BALANZA_1',
                    'birds_per_cage' => 10,
                    'cage_count' => 1,
                    'read_weight_kg' => 22,
                    'gross_weight_kg' => 22,
                    'weighed_at' => $weighedAt,
                ],
                [
                    'local_id' => 2,
                    'chicken_type_code' => TipoPollo::CHICKEN_DRESSED,
                    'chicken_condition' => Pesada::CHICKEN_CONDITION_DEAD,
                    'chicken_sex' => Pesada::SEX_FEMALE,
                    'cage_type_code' => 'JAVA_700',
                    'weight_source' => 'MANUAL',
                    'birds_per_cage' => 15,
                    'cage_count' => 1,
                    'read_weight_kg' => 25,
                    'gross_weight_kg' => 25,
                    'weighed_at' => $weighedAt,
                ],
            ],
        ];
    }

    private function createGeneralPrices(): void
    {
        $listId = DB::table('listas_precios')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tercero_id' => null,
            'codigo' => 'GENERAL-VENTA',
            'nombre' => 'Lista general de venta',
            'operacion' => 'VENTA',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $prices = [
            TipoPollo::CHICKEN_LIVE => 8.75,
            TipoPollo::CHICKEN_DRESSED => 9.75,
            TipoPollo::CHICKEN_PROCESSED => 10.75,
        ];
        $typeIds = DB::table('tipos_pollo')
            ->whereIn('codigo', array_keys($prices))
            ->pluck('id', 'codigo');

        foreach ($prices as $code => $price) {
            DB::table('precios_historial')->insert([
                'lista_precio_id' => $listId,
                'tipo_pollo_id' => $typeIds[$code],
                'precio_kg' => $price,
                'vigente_desde' => now()->subMinute(),
                'vigente_hasta' => null,
                'motivo_cambio' => 'Configuración administrativa',
                'reemplaza_precio_id' => null,
                'registrado_por' => $this->user->id,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * @param  array{0: float, 1: float, 2: float}  $prices
     * @return array<string, mixed>
     */
    private function partyPayload(string $name, string $document, array $prices): array
    {
        return [
            'nombre_razon_social' => $name,
            'numero_documento' => $document,
            'direccion' => 'Av. Principal 123',
            'precios' => [
                TipoPollo::CHICKEN_LIVE => $prices[0],
                TipoPollo::CHICKEN_DRESSED => $prices[1],
                TipoPollo::CHICKEN_PROCESSED => $prices[2],
            ],
        ];
    }
}
