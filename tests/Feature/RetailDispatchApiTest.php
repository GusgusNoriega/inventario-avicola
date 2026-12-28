<?php

namespace Tests\Feature;

use App\Models\AjustePesoMinorista;
use App\Models\Balanza;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tercero;
use App\Models\TicketDespacho;
use App\Models\TipoPollo;
use App\Models\User;
use App\Services\ClientJourneyPriceService;
use App\Services\DispatchTicketVoidService;
use App\Services\FinancialMovementService;
use App\Services\ReportDataService;
use App\Services\RetailDispatchReportService;
use App\Services\RetailPublicSale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Support\InteractsWithAccessControl;
use Tests\TestCase;

class RetailDispatchApiTest extends TestCase
{
    use InteractsWithAccessControl;
    use RefreshDatabase;

    private User $user;

    private int $branchId;

    private int $clientId;

    private int $typeId;

    private int $priceHistoryId;

    private int $deliveryVehicleId;

    private int $deliveryDriverId;

    private int $cashAccountId;

    private int $cashMethodId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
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

        $financialEntityId = DB::table('entidades_financieras')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tipo' => 'PROPIA',
            'tipo_documento' => 'RUC',
            'numero_documento' => '20999999991',
            'razon_social' => 'Caja minorista de prueba',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->cashAccountId = DB::table('cuentas_financieras')->insertGetId([
            'entidad_financiera_id' => $financialEntityId,
            'tipo' => 'CAJA',
            'alias' => 'Caja principal',
            'moneda' => 'PEN',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->cashMethodId = (int) DB::table('metodos_pago')
            ->where('codigo', 'EFECTIVO')
            ->value('id');

        $permissions = collect(['DESPACHOS_VER', 'DESPACHOS_CREAR'])
            ->map(fn (string $code) => Permission::query()->create([
                'codigo' => $code,
                'descripcion' => $code,
            ]));
        $role = Role::query()->create([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'OPERADOR',
            'nombre' => 'Operador',
        ]);
        $role->permissions()->attach($permissions);
        $this->user->roles()->attach($role);
        Sanctum::actingAs($this->user, ['api']);

        $this->typeId = DB::table('tipos_pollo')->insertGetId([
            'codigo' => TipoPollo::CHICKEN_DRESSED,
            'nombre' => 'Pollo pelado',
            'permite_despacho' => true,
            'estado' => TipoPollo::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->clientId = DB::table('terceros')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tipo_documento' => 'RUC',
            'numero_documento' => '20111111111',
            'nombre_razon_social' => 'Cliente minorista',
            'direccion' => 'Mercado principal',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tercero_roles')->insert([
            'tercero_id' => $this->clientId,
            'rol' => 'CLIENTE',
            'created_at' => now(),
        ]);
        $listId = DB::table('listas_precios')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tercero_id' => $this->clientId,
            'codigo' => 'CLIENTE-MINORISTA',
            'nombre' => 'Precios cliente minorista',
            'operacion' => 'VENTA',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->priceHistoryId = DB::table('precios_historial')->insertGetId([
            'lista_precio_id' => $listId,
            'tipo_pollo_id' => $this->typeId,
            'precio_kg' => 8.5,
            'vigente_desde' => now()->subMinute(),
            'vigente_hasta' => null,
            'registrado_por' => $this->user->id,
            'created_at' => now(),
        ]);
        $this->deliveryVehicleId = DB::table('vehiculos')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'placa' => 'MIN-001',
            'marca' => 'Toyota',
            'modelo' => 'Dyna',
            'descripcion' => 'Camion minorista',
            'es_propio' => true,
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->deliveryDriverId = DB::table('conductores')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'nombre_completo' => 'CHOFER MINORISTA',
            'tipo_documento' => 'CC',
            'numero_documento' => '123456',
            'telefono' => '3001234567',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_catalog_returns_prices_adjustments_and_the_exclusive_retail_scale(): void
    {
        DB::table('tipos_pollo')->insert([
            [
                'codigo' => TipoPollo::CHICKEN_LIVE,
                'nombre' => 'Pollo vivo',
                'permite_despacho' => true,
                'estado' => TipoPollo::STATUS_ACTIVE,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'codigo' => TipoPollo::CHICKEN_PROCESSED,
                'nombre' => 'Pollo beneficiado',
                'permite_despacho' => true,
                'estado' => TipoPollo::STATUS_ACTIVE,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->getJson('/api/v1/despacho-minorista/catalogo')
            ->assertOk()
            ->assertJsonPath('data.ticket_title', 'DISTRIBUIDORA DIEGO ALBERTO')
            ->assertJsonPath('data.clients.0.id', $this->clientId)
            ->assertJsonPath('data.clients.0.prices.POLLO_PELADO.price_kg', 8.5)
            ->assertJsonPath('data.clients.0.prices.POLLO_PELADO.source', 'CLIENTE')
            ->assertJsonPath('data.delivery_trucks.0.id', $this->deliveryVehicleId)
            ->assertJsonPath('data.delivery_trucks.0.plate', 'MIN-001')
            ->assertJsonPath('data.delivery_drivers.0.id', $this->deliveryDriverId)
            ->assertJsonPath('data.delivery_drivers.0.name', 'CHOFER MINORISTA')
            ->assertJsonCount(3, 'data.chicken_types')
            ->assertJsonPath('data.chicken_types.0.code', TipoPollo::TURKEY)
            ->assertJsonPath('data.chicken_types.1.code', TipoPollo::CHICKEN_DRESSED)
            ->assertJsonPath('data.chicken_types.2.code', TipoPollo::CHICKEN_PROCESSED)
            ->assertJsonMissing(['code' => TipoPollo::CHICKEN_LIVE])
            ->assertJsonPath('data.tray_types.0.code', 'BANDEJA_ESTANDAR')
            ->assertJsonPath('data.tray_types.0.weight_kg', 2.5)
            ->assertJsonPath('data.tray_types.0.bird_capacity', 5)
            ->assertJsonPath('data.adjustments.0.code', AjustePesoMinorista::MALE_CLOSED)
            ->assertJsonPath('data.adjustments.0.is_default', true)
            ->assertJsonCount(5, 'data.adjustments')
            ->assertJsonPath('data.adjustments.4.code', AjustePesoMinorista::TURKEY)
            ->assertJsonPath('data.scale.code', 'BALANZA_MINORISTA')
            ->assertJsonPath('data.scale.connection_mode', 'SERIAL')
            ->assertJsonPath('data.scale.configuration.baudRate', 9600)
            ->assertJsonMissingPath('data.financial')
            ->assertJsonMissingPath('data.cage_types');

        $this->assertDatabaseHas('balanzas', [
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_MINORISTA',
        ]);
        $this->assertDatabaseHas('configuraciones_despacho_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'sucursal_id' => $this->branchId,
            'estacion' => 1,
            'metodo_pago_id' => $this->cashMethodId,
            'cuenta_destino_id' => $this->cashAccountId,
        ]);
    }

    public function test_retail_configuration_updates_only_the_retail_scale_and_company_adjustments(): void
    {
        DB::table('balanzas')->insert([
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_1',
            'nombre' => 'Balanza mayorista',
            'modo_conexion' => 'BLUETOOTH',
            'dispositivo' => 'Mayorista',
            'configuracion' => null,
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson('/api/v1/despacho-minorista/configuracion', [
            'scale' => [
                'connection_mode' => 'serial',
                'device' => 'COM7',
                'configuration' => [
                    'baudRate' => 19200,
                    'dataBits' => 7,
                    'stopBits' => 2,
                    'parity' => 'EVEN',
                    'flowControl' => 'HARDWARE',
                    'profileId' => null,
                    'profileLabel' => null,
                ],
            ],
            'default_adjustment_code' => AjustePesoMinorista::FEMALE_OPEN,
            'adjustments' => [
                ['code' => AjustePesoMinorista::MALE_CLOSED, 'additional_grams' => 120],
                ['code' => AjustePesoMinorista::FEMALE_OPEN, 'additional_grams' => 275],
            ],
        ])->assertOk()
            ->assertJsonPath('data.scale.code', 'BALANZA_MINORISTA')
            ->assertJsonPath('data.scale.device', 'COM7')
            ->assertJsonPath('data.scale.configuration.baudRate', 19200)
            ->assertJsonPath('data.scale.configuration.parity', 'even');

        $this->assertDatabaseHas('ajustes_peso_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'estacion' => 1,
            'codigo' => AjustePesoMinorista::FEMALE_OPEN,
            'gramos_adicionales' => 275,
            'predeterminado' => true,
        ]);
        $this->assertDatabaseHas('ajustes_peso_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'estacion' => 1,
            'codigo' => AjustePesoMinorista::MALE_CLOSED,
            'gramos_adicionales' => 120,
            'predeterminado' => false,
        ]);
        $this->assertDatabaseHas('balanzas', [
            'codigo' => 'BALANZA_1',
            'modo_conexion' => 'BLUETOOTH',
            'dispositivo' => 'Mayorista',
        ]);
    }

    public function test_retail_configuration_can_update_adjustments_without_resending_physical_scale_settings(): void
    {
        $this->getJson('/api/v1/despacho-minorista/catalogo')->assertOk();

        $this->putJson('/api/v1/despacho-minorista/configuracion', [
            'default_adjustment_code' => AjustePesoMinorista::MALE_OPEN,
            'adjustments' => [[
                'code' => AjustePesoMinorista::MALE_OPEN,
                'additional_grams' => 85,
            ]],
        ])->assertOk()
            ->assertJsonPath('data.scale.code', 'BALANZA_MINORISTA')
            ->assertJsonPath('data.scale.connection_mode', 'SERIAL')
            ->assertJsonPath('data.scale.device', null);

        $this->assertDatabaseHas('ajustes_peso_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'estacion' => 1,
            'codigo' => AjustePesoMinorista::MALE_OPEN,
            'gramos_adicionales' => 85,
            'predeterminado' => true,
        ]);
        $this->assertDatabaseHas('balanzas', [
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_MINORISTA',
            'modo_conexion' => 'SERIAL',
            'dispositivo' => null,
        ]);
    }

    public function test_retail_configuration_rejects_an_empty_scale_object(): void
    {
        $this->putJson('/api/v1/despacho-minorista/configuracion', [
            'scale' => [],
            'default_adjustment_code' => AjustePesoMinorista::MALE_CLOSED,
            'adjustments' => [[
                'code' => AjustePesoMinorista::MALE_CLOSED,
                'additional_grams' => 0,
            ]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('scale');

        $this->assertDatabaseCount('balanzas', 0);
        $this->assertDatabaseCount('ajustes_peso_minorista', 0);
    }

    public function test_second_retail_station_shares_clients_and_prices_but_has_independent_adjustments_and_scale(): void
    {
        $this->getJson('/api/v1/despacho-minorista/catalogo')
            ->assertOk()
            ->assertJsonPath('data.scale.code', 'BALANZA_MINORISTA');

        $this->getJson('/api/v1/despacho-minorista-2/catalogo')
            ->assertOk()
            ->assertJsonPath('data.ticket_title', 'DISTRIBUIDORA DIEGO ALBERTO')
            ->assertJsonPath('data.clients.0.id', $this->clientId)
            ->assertJsonPath('data.clients.0.prices.POLLO_PELADO.price_kg', 8.5)
            ->assertJsonPath('data.scale.code', 'BALANZA_MINORISTA_2');

        $this->putJson('/api/v1/despacho-minorista-2/configuracion', [
            'scale' => [
                'connection_mode' => 'BLUETOOTH',
                'device' => 'Balanza puesto 2',
                'configuration' => [
                    'baudRate' => 19200,
                    'dataBits' => 8,
                    'stopBits' => 1,
                    'parity' => 'none',
                    'flowControl' => 'none',
                    'profileId' => 'ble-station-2',
                    'profileLabel' => 'Puesto 2',
                ],
            ],
            'default_adjustment_code' => AjustePesoMinorista::MALE_CLOSED,
            'adjustments' => [[
                'code' => AjustePesoMinorista::MALE_CLOSED,
                'additional_grams' => 135,
            ]],
        ])->assertOk()
            ->assertJsonPath('data.scale.code', 'BALANZA_MINORISTA_2')
            ->assertJsonPath('data.scale.device', 'Balanza puesto 2');

        $this->assertDatabaseHas('balanzas', [
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_MINORISTA',
            'dispositivo' => null,
        ]);
        $this->assertDatabaseHas('balanzas', [
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_MINORISTA_2',
            'dispositivo' => 'Balanza puesto 2',
        ]);

        $this->getJson('/api/v1/despacho-minorista/catalogo')
            ->assertOk()
            ->assertJsonPath('data.scale.device', null)
            ->assertJsonPath('data.adjustments.0.additional_grams', 0);
        $this->getJson('/api/v1/despacho-minorista-2/catalogo')
            ->assertOk()
            ->assertJsonPath('data.adjustments.0.additional_grams', 135);

        $this->assertDatabaseHas('ajustes_peso_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'estacion' => 1,
            'codigo' => AjustePesoMinorista::MALE_CLOSED,
            'gramos_adicionales' => 0,
        ]);
        $this->assertDatabaseHas('ajustes_peso_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'estacion' => 2,
            'codigo' => AjustePesoMinorista::MALE_CLOSED,
            'gramos_adicionales' => 135,
        ]);

        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = 'BALANZA_MINORISTA_2';
        $ticketId = $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.ticket_title', 'DISTRIBUIDORA DIEGO ALBERTO')
            ->assertJsonPath('data.weighings.0.weight_source', 'BALANZA_MINORISTA_2')
            ->json('data.id');

        $this->assertTrue(
            DB::table('pesadas')
                ->join(
                    'ajustes_peso_minorista',
                    'ajustes_peso_minorista.id',
                    '=',
                    'pesadas.ajuste_peso_minorista_id'
                )
                ->where('pesadas.ticket_id', $ticketId)
                ->where('ajustes_peso_minorista.estacion', 2)
                ->exists()
        );
        $this->assertTrue(
            DB::table('pesadas')
                ->join('lecturas_balanza', 'lecturas_balanza.id', '=', 'pesadas.lectura_balanza_id')
                ->join('balanzas', 'balanzas.id', '=', 'lecturas_balanza.balanza_id')
                ->where('pesadas.ticket_id', $ticketId)
                ->where('balanzas.codigo', 'BALANZA_MINORISTA_2')
                ->exists()
        );
    }

    public function test_web_session_on_an_unlisted_same_origin_alias_can_load_the_second_station_catalog(): void
    {
        config([
            'sanctum.stateful' => ['otra-instalacion.example'],
            'session.driver' => 'database',
        ]);

        $this->user->forceFill([
            'password_hash' => 'Clave-web-123',
        ])->save();

        $this->resetResolvedWebSession();
        $this->app['auth']->shouldUse('web');

        $origin = 'https://www.instalacion-alterna.example';
        $hostHeaders = ['Host' => 'www.instalacion-alterna.example'];
        $this->withServerVariables([
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
        ]);

        $loginResponse = $this->withHeaders($hostHeaders)
            ->post("{$origin}/login", [
                'login' => $this->user->email,
                'password' => 'Clave-web-123',
            ])
            ->assertRedirect('/');

        $sessionCookie = collect($loginResponse->headers->getCookies())
            ->first(fn ($cookie): bool => $cookie->getName() === config('session.cookie'));

        $this->assertNotNull($sessionCookie);
        $this->withCredentials()->withUnencryptedCookie(
            $sessionCookie->getName(),
            $sessionCookie->getValue(),
        );

        $this->resetResolvedWebSession();

        $this->withHeaders($hostHeaders)
            ->getJson("{$origin}/api/v1/despacho-minorista-2/catalogo")
            ->assertUnauthorized();

        $this->resetResolvedWebSession();

        $this->withHeaders([
            ...$hostHeaders,
            'Sec-Fetch-Site' => 'same-origin',
        ])->getJson("{$origin}/api/v1/despacho-minorista-2/catalogo")
            ->assertOk()
            ->assertJsonPath('data.clients.0.id', $this->clientId)
            ->assertJsonPath('data.scale.code', 'BALANZA_MINORISTA_2');
    }

    public function test_retail_payment_defaults_are_persisted_independently_for_both_stations(): void
    {
        $entityId = (int) DB::table('cuentas_financieras')
            ->where('id', $this->cashAccountId)
            ->value('entidad_financiera_id');
        $bankAccountId = DB::table('cuentas_financieras')->insertGetId([
            'entidad_financiera_id' => $entityId,
            'tipo' => 'BANCO',
            'alias' => 'Cuenta bancaria puesto 2',
            'banco' => 'Banco de prueba',
            'numero_cuenta' => '001122334455',
            'moneda' => 'PEN',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $transferMethodId = (int) DB::table('metodos_pago')
            ->where('codigo', 'TRANSFERENCIA')
            ->value('id');

        $this->getJson('/api/v1/despacho-minorista/catalogo')->assertOk();
        $this->getJson('/api/v1/despacho-minorista-2/catalogo')->assertOk();

        $this->putJson(
            '/api/v1/despacho-minorista/configuracion',
            $this->configurationPayload([
                'method_id' => $this->cashMethodId,
                'account_id' => $this->cashAccountId,
            ])
        )->assertOk()
            ->assertJsonPath('data.payment_defaults.method_id', $this->cashMethodId)
            ->assertJsonPath('data.payment_defaults.account_id', $this->cashAccountId);

        $this->putJson(
            '/api/v1/despacho-minorista-2/configuracion',
            $this->configurationPayload([
                'method_id' => $transferMethodId,
                'account_id' => $bankAccountId,
            ])
        )->assertOk()
            ->assertJsonPath('data.payment_defaults.method_id', $transferMethodId)
            ->assertJsonPath('data.payment_defaults.account_id', $bankAccountId);

        $this->getJson('/api/v1/despacho-minorista/catalogo')
            ->assertOk()
            ->assertJsonMissingPath('data.financial');
        $this->getJson('/api/v1/despacho-minorista-2/catalogo')
            ->assertOk()
            ->assertJsonMissingPath('data.financial');

        $this->assertDatabaseHas('configuraciones_despacho_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'sucursal_id' => $this->branchId,
            'estacion' => 1,
            'metodo_pago_id' => $this->cashMethodId,
            'cuenta_destino_id' => $this->cashAccountId,
        ]);
        $this->assertDatabaseHas('configuraciones_despacho_minorista', [
            'empresa_id' => $this->user->empresa_id,
            'sucursal_id' => $this->branchId,
            'estacion' => 2,
            'metodo_pago_id' => $transferMethodId,
            'cuenta_destino_id' => $bankAccountId,
        ]);
    }

    public function test_retail_payment_defaults_reject_invalid_method_or_account(): void
    {
        $inactiveMethodId = (int) DB::table('metodos_pago')
            ->where('codigo', 'YAPE')
            ->value('id');
        DB::table('metodos_pago')
            ->where('id', $inactiveMethodId)
            ->update(['estado' => 'INACTIVO']);

        $this->putJson(
            '/api/v1/despacho-minorista/configuracion',
            $this->configurationPayload([
                'method_id' => $inactiveMethodId,
                'account_id' => $this->cashAccountId,
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment_defaults.method_id');

        $otherUser = User::factory()->create();
        $foreignEntityId = DB::table('entidades_financieras')->insertGetId([
            'empresa_id' => $otherUser->empresa_id,
            'tipo' => 'PROPIA',
            'razon_social' => 'Caja de otra empresa',
            'estado' => 'ACTIVO',
            'created_by' => $otherUser->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $foreignAccountId = DB::table('cuentas_financieras')->insertGetId([
            'entidad_financiera_id' => $foreignEntityId,
            'tipo' => 'CAJA',
            'alias' => 'Caja ajena',
            'moneda' => 'PEN',
            'estado' => 'ACTIVO',
            'created_by' => $otherUser->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson(
            '/api/v1/despacho-minorista/configuracion',
            $this->configurationPayload([
                'method_id' => $this->cashMethodId,
                'account_id' => $foreignAccountId,
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment_defaults.account_id');

        $ownEntityId = (int) DB::table('cuentas_financieras')
            ->where('id', $this->cashAccountId)
            ->value('entidad_financiera_id');
        $usdAccountId = DB::table('cuentas_financieras')->insertGetId([
            'entidad_financiera_id' => $ownEntityId,
            'tipo' => 'BANCO',
            'alias' => 'Cuenta USD no compatible',
            'moneda' => 'USD',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson(
            '/api/v1/despacho-minorista/configuracion',
            $this->configurationPayload([
                'method_id' => $this->cashMethodId,
                'account_id' => $usdAccountId,
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment_defaults.account_id');

        $this->putJson(
            '/api/v1/despacho-minorista/configuracion',
            $this->configurationPayload([
                'method_id' => $this->cashMethodId,
                'account_id' => null,
            ])
        )->assertUnprocessable()
            ->assertJsonValidationErrors('payment_defaults.account_id');
    }

    public function test_retail_dispatch_applies_adjustment_per_bird_and_stores_snapshots(): void
    {
        $this->getJson('/api/v1/despacho-minorista/catalogo')->assertOk();
        DB::table('ajustes_peso_minorista')
            ->where('empresa_id', $this->user->empresa_id)
            ->where('estacion', 1)
            ->where('codigo', AjustePesoMinorista::FEMALE_CLOSED)
            ->update(['gramos_adicionales' => 250]);
        DB::table('tipos_bandeja')
            ->where('codigo', 'BANDEJA_ESTANDAR')
            ->update(['peso_kg' => 0.5]);
        $payload = $this->payload();
        $payload['weighings'][0]['adjustment_code'] = AjustePesoMinorista::FEMALE_CLOSED;

        $response = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('already_registered', false)
            ->assertJsonPath('data.ticket_title', 'DISTRIBUIDORA DIEGO ALBERTO')
            ->assertJsonPath('data.channel', TicketDespacho::CHANNEL_RETAIL)
            ->assertJsonPath('data.operation_type', TicketDespacho::OPERATION_DISPATCH)
            ->assertJsonPath('data.client.id', $this->clientId)
            ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_COMPANY_TRUCK)
            ->assertJsonPath('data.delivery.vehicle.id', $this->deliveryVehicleId)
            ->assertJsonPath('data.delivery.vehicle.plate', 'MIN-001')
            ->assertJsonPath('data.delivery.driver.id', $this->deliveryDriverId)
            ->assertJsonPath('data.delivery.driver.name', 'CHOFER MINORISTA')
            ->assertJsonPath('data.totals.trays', 2)
            ->assertJsonPath('data.totals.birds', 10)
            ->assertJsonPath('data.totals.read_weight_kg', 12)
            ->assertJsonPath('data.totals.gross_weight_kg', 14.5)
            ->assertJsonPath('data.totals.net_weight_kg', 13.5)
            ->assertJsonPath('data.totals.amount', 114.75)
            ->assertJsonPath('data.weighings.0.chicken_sex', 'HEMBRA')
            ->assertJsonPath('data.weighings.0.presentation', 'CERRADA')
            ->assertJsonPath('data.weighings.0.adjustment.additional_grams', 250)
            ->assertJsonPath('data.weighings.0.weight_source', 'BALANZA_MINORISTA');

        $this->assertStringStartsWith('M-', $response->json('data.code'));
        $this->assertDatabaseHas('tickets_despacho', [
            'canal' => TicketDespacho::CHANNEL_RETAIL,
            'tipo_operacion' => TicketDespacho::OPERATION_DISPATCH,
            'cliente_destino_id' => $this->clientId,
            'vehiculo_entrega_id' => $this->deliveryVehicleId,
            'conductor_entrega_id' => $this->deliveryDriverId,
        ]);
        $this->assertDatabaseHas('pesadas', [
            'tipo_java_id' => null,
            'aves_por_java' => null,
            'cantidad_javas' => null,
            'peso_java_kg_snapshot' => null,
            'sexo' => 'HEMBRA',
            'presentacion_pollo' => 'CERRADA',
            'ajuste_peso_gramos' => 250,
            'origen_peso' => 'BALANZA_MINORISTA',
            'aves_por_bandeja' => 5,
            'cantidad_bandejas' => 2,
            'cantidad_aves' => 10,
            'peso_bandeja_kg_snapshot' => 0.5,
            'peso_leido_kg' => 12,
            'peso_bruto_kg' => 14.5,
            'tara_total_kg' => 1,
            'peso_neto_kg' => 13.5,
        ]);
        $readingId = DB::table('pesadas')->where('numero', 1)->value('lectura_balanza_id');
        $this->assertNotNull($readingId);
        $this->assertDatabaseHas('lecturas_balanza', [
            'id' => $readingId,
            'peso_kg' => 12,
            'trama_cruda' => null,
            'modo_conexion' => null,
            'dispositivo' => null,
            'capturada_por' => $this->user->id,
        ]);
        $this->assertDatabaseHas('balanzas', [
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_MINORISTA',
        ]);
        $this->assertDatabaseHas('movimientos_javas', [
            'ticket_despacho_id' => $response->json('data.id'),
            'cliente_id' => $this->clientId,
            'tipo' => 'DESPACHO',
            'cantidad' => 0,
            'cantidad_bandejas' => 2,
            'vehiculo_id' => $this->deliveryVehicleId,
            'conductor_id' => $this->deliveryDriverId,
        ]);
    }

    public function test_retail_scale_reading_metadata_is_audited_and_manual_weight_creates_no_reading(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['scale_reading'] = [
            'raw_frame' => 'ST,GS,+00012.345kg',
            'connection_mode' => 'bluetooth',
            'device_name' => '  Balanza caja 1  ',
            'captured_at' => '2026-07-22T15:15:30Z',
        ];

        $ticketId = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->json('data.id');

        $reading = DB::table('lecturas_balanza')
            ->join('balanzas', 'balanzas.id', '=', 'lecturas_balanza.balanza_id')
            ->where('balanzas.codigo', 'BALANZA_MINORISTA')
            ->select('lecturas_balanza.*')
            ->sole();
        $this->assertSame('ST,GS,+00012.345kg', $reading->trama_cruda);
        $this->assertSame('BLUETOOTH', $reading->modo_conexion);
        $this->assertSame('Balanza caja 1', $reading->dispositivo);
        $this->assertSame('2026-07-22 10:15:30', $reading->capturada_at);
        $this->assertSame($this->user->id, (int) $reading->capturada_por);
        $this->assertDatabaseHas('pesadas', [
            'ticket_id' => $ticketId,
            'lectura_balanza_id' => $reading->id,
            'origen_peso' => 'BALANZA_MINORISTA',
        ]);

        $manualPayload = $this->payload();
        $manualPayload['weighings'][0]['weight_source'] = 'MANUAL';
        $manualPayload['weighings'][0]['scale_reading'] = $payload['weighings'][0]['scale_reading'];
        $manualTicketId = $this->postJson('/api/v1/despacho-minorista/tickets', $manualPayload)
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseCount('lecturas_balanza', 1);
        $this->assertDatabaseHas('pesadas', [
            'ticket_id' => $manualTicketId,
            'lectura_balanza_id' => null,
            'origen_peso' => 'MANUAL',
        ]);
    }

    public function test_both_retail_stations_register_repeated_equal_scale_readings_as_separate_weighings(): void
    {
        foreach ([
            1 => [
                'base_url' => '/api/v1/despacho-minorista',
                'weight_source' => 'BALANZA_MINORISTA',
            ],
            2 => [
                'base_url' => '/api/v1/despacho-minorista-2',
                'weight_source' => 'BALANZA_MINORISTA_2',
            ],
        ] as $station => $stationData) {
            $capturedAt = now('America/Lima')->subMinute()->startOfSecond()->toIso8601String();
            $payload = $this->payload();
            $payload['weighings'][0]['weight_source'] = $stationData['weight_source'];
            $payload['weighings'][0]['read_weight_kg'] = 0.950;
            $payload['weighings'][0]['tray_count'] = 0;
            unset($payload['delivery']);
            $payload['weighings'][0]['weighed_at'] = $capturedAt;
            $payload['weighings'][0]['scale_reading'] = [
                'raw_frame' => 'ST,NET 0.950 kg',
                'connection_mode' => 'SERIAL',
                'device_name' => "Balanza minorista {$station}",
                'captured_at' => $capturedAt,
            ];
            $secondWeighing = $payload['weighings'][0];
            $secondWeighing['local_id'] = 2;
            $payload['weighings'][] = $secondWeighing;

            $response = $this->postJson("{$stationData['base_url']}/tickets", $payload)
                ->assertCreated()
                ->assertJsonCount(2, 'data.weighings')
                ->assertJsonPath('data.weighings.0.read_weight_kg', 0.95)
                ->assertJsonPath('data.weighings.1.read_weight_kg', 0.95);

            $ticketId = (int) $response->json('data.id');
            $this->assertSame(
                2,
                DB::table('pesadas')->where('ticket_id', $ticketId)->count()
            );
            $this->assertSame(
                2,
                DB::table('pesadas')
                    ->where('ticket_id', $ticketId)
                    ->where('origen_peso', $stationData['weight_source'])
                    ->where('peso_leido_kg', 0.950)
                    ->distinct()
                    ->count('lectura_balanza_id')
            );
        }
    }

    public function test_missing_adjustment_uses_the_company_default(): void
    {
        $payload = $this->payload();
        unset($payload['weighings'][0]['adjustment_code']);

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.weighings.0.adjustment.code', AjustePesoMinorista::MALE_CLOSED)
            ->assertJsonPath('data.weighings.0.chicken_sex', 'MACHO')
            ->assertJsonPath('data.weighings.0.presentation', 'CERRADO');
    }

    public function test_registered_client_dispatch_with_trays_requires_delivery_mode(): void
    {
        $payload = $this->payload();
        unset($payload['delivery']);

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'delivery',
                'delivery.mode',
            ]);

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_first_retail_station_registers_a_deferred_delivery_without_fleet(): void
    {
        $payload = $this->payload();
        $payload['delivery'] = [
            'mode' => TicketDespacho::DELIVERY_MODE_PENDING_ASSIGNMENT,
        ];

        $response = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_PENDING_ASSIGNMENT)
            ->assertJsonPath('data.delivery.vehicle', null)
            ->assertJsonPath('data.delivery.driver', null)
            ->assertJsonPath('data.totals.trays', 2);
        $ticketId = (int) $response->json('data.id');

        $this->assertDatabaseHas('tickets_despacho', [
            'id' => $ticketId,
            'cliente_destino_id' => $this->clientId,
            'vehiculo_entrega_id' => null,
            'conductor_entrega_id' => null,
            'asignacion_transporte_posterior' => true,
        ]);
        $this->assertDatabaseHas('movimientos_javas', [
            'ticket_despacho_id' => $ticketId,
            'cliente_id' => $this->clientId,
            'cantidad_bandejas' => 2,
            'vehiculo_id' => null,
            'conductor_id' => null,
        ]);

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertOk()
            ->assertJsonPath('already_registered', true)
            ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_PENDING_ASSIGNMENT);
        $this->assertSame(
            1,
            DB::table('movimientos_javas')
                ->where('ticket_despacho_id', $ticketId)
                ->count()
        );
    }

    public function test_second_retail_station_registers_a_deferred_delivery_without_fleet(): void
    {
        $payload = $this->payload();
        $payload['delivery'] = [
            'mode' => TicketDespacho::DELIVERY_MODE_PENDING_ASSIGNMENT,
        ];
        $payload['weighings'][0]['weight_source'] = 'BALANZA_MINORISTA_2';

        $response = $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_PENDING_ASSIGNMENT)
            ->assertJsonPath('data.delivery.vehicle', null)
            ->assertJsonPath('data.delivery.driver', null)
            ->assertJsonPath('data.totals.trays', 2);
        $ticketId = (int) $response->json('data.id');

        $this->assertDatabaseHas('tickets_despacho', [
            'id' => $ticketId,
            'cliente_destino_id' => $this->clientId,
            'vehiculo_entrega_id' => null,
            'conductor_entrega_id' => null,
            'asignacion_transporte_posterior' => true,
        ]);
        $this->assertDatabaseHas('movimientos_javas', [
            'ticket_despacho_id' => $ticketId,
            'cliente_id' => $this->clientId,
            'cantidad_bandejas' => 2,
            'vehiculo_id' => null,
            'conductor_id' => null,
        ]);

        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertOk()
            ->assertJsonPath('already_registered', true)
            ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_PENDING_ASSIGNMENT);
        $this->assertSame(
            1,
            DB::table('movimientos_javas')
                ->where('ticket_despacho_id', $ticketId)
                ->count()
        );
    }

    public function test_internal_client_from_both_retail_stations_is_not_marked_as_pending_transport(): void
    {
        DB::table('terceros')
            ->where('id', $this->clientId)
            ->update(['es_cliente_interno' => true]);

        foreach ([
            [
                'endpoint' => '/api/v1/despacho-minorista/tickets',
                'weight_source' => 'BALANZA_MINORISTA',
            ],
            [
                'endpoint' => '/api/v1/despacho-minorista-2/tickets',
                'weight_source' => 'BALANZA_MINORISTA_2',
            ],
        ] as $station) {
            $payload = $this->payload();
            $payload['delivery'] = [
                'mode' => TicketDespacho::DELIVERY_MODE_PENDING_ASSIGNMENT,
            ];
            $payload['weighings'][0]['weight_source'] = $station['weight_source'];

            $ticketId = $this->postJson($station['endpoint'], $payload)
                ->assertCreated()
                ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_CUSTOMER_PICKUP)
                ->json('data.id');

            $this->assertDatabaseHas('tickets_despacho', [
                'id' => $ticketId,
                'asignacion_transporte_posterior' => false,
                'vehiculo_entrega_id' => null,
                'conductor_entrega_id' => null,
            ]);
        }
    }

    public function test_dispatch_without_trays_rejects_transport_selection(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['tray_count'] = 0;

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('delivery')
            ->assertJsonPath(
                'errors.delivery.0',
                'No selecciones transporte cuando el ticket no lleva bandejas.'
            );

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_customer_pickup_keeps_trays_on_the_client_without_fleet_at_both_retail_stations(): void
    {
        DB::table('vehiculos')->update(['estado' => 'INACTIVO']);
        DB::table('conductores')->update(['estado' => 'INACTIVO']);

        foreach ([
            [
                'endpoint' => '/api/v1/despacho-minorista/tickets',
                'weight_source' => 'BALANZA_MINORISTA',
            ],
            [
                'endpoint' => '/api/v1/despacho-minorista-2/tickets',
                'weight_source' => 'BALANZA_MINORISTA_2',
            ],
        ] as $station) {
            $payload = $this->payload();
            $payload['delivery'] = [
                'mode' => TicketDespacho::DELIVERY_MODE_CUSTOMER_PICKUP,
            ];
            $payload['weighings'][0]['weight_source'] = $station['weight_source'];

            $response = $this->postJson($station['endpoint'], $payload)
                ->assertCreated()
                ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_CUSTOMER_PICKUP)
                ->assertJsonPath('data.delivery.vehicle', null)
                ->assertJsonPath('data.delivery.driver', null)
                ->assertJsonPath('data.totals.trays', 2);
            $ticketId = (int) $response->json('data.id');

            $this->assertDatabaseHas('tickets_despacho', [
                'id' => $ticketId,
                'cliente_destino_id' => $this->clientId,
                'vehiculo_entrega_id' => null,
                'conductor_entrega_id' => null,
            ]);
            $this->assertDatabaseHas('pesadas', [
                'ticket_id' => $ticketId,
                'cantidad_bandejas' => 2,
                'cantidad_aves' => 10,
            ]);
            $this->assertDatabaseHas('movimientos_javas', [
                'ticket_despacho_id' => $ticketId,
                'cliente_id' => $this->clientId,
                'tipo' => 'DESPACHO',
                'cantidad_bandejas' => 2,
                'vehiculo_id' => null,
                'conductor_id' => null,
            ]);

            $this->postJson($station['endpoint'], $payload)
                ->assertOk()
                ->assertJsonPath('already_registered', true)
                ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_CUSTOMER_PICKUP);
            $this->assertSame(
                1,
                DB::table('movimientos_javas')
                    ->where('ticket_despacho_id', $ticketId)
                    ->count()
            );
        }

        $this->getJson('/api/v1/control-javas')
            ->assertOk()
            ->assertJsonPath('data.summary.tray_total_pending', 4)
            ->assertJsonPath('data.clients.0.id', $this->clientId)
            ->assertJsonPath('data.clients.0.tray_balance', 4);
    }

    public function test_company_truck_mode_requires_vehicle_and_driver(): void
    {
        $payload = $this->payload();
        $payload['delivery'] = [
            'mode' => TicketDespacho::DELIVERY_MODE_COMPANY_TRUCK,
        ];

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'delivery.vehicle_id',
                'delivery.driver_id',
            ]);

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_customer_pickup_rejects_residual_vehicle_and_driver(): void
    {
        $payload = $this->payload();
        $payload['delivery']['mode'] = TicketDespacho::DELIVERY_MODE_CUSTOMER_PICKUP;

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'delivery.vehicle_id',
                'delivery.driver_id',
            ]);

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_retail_dispatch_rejects_an_unknown_delivery_mode(): void
    {
        $payload = $this->payload();
        $payload['delivery'] = ['mode' => 'MODO_DESCONOCIDO'];

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('delivery.mode');

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_legacy_company_truck_payload_without_mode_remains_compatible(): void
    {
        $payload = $this->payload();
        unset($payload['delivery']['mode']);

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.delivery.mode', TicketDespacho::DELIVERY_MODE_COMPANY_TRUCK)
            ->assertJsonPath('data.delivery.vehicle.id', $this->deliveryVehicleId)
            ->assertJsonPath('data.delivery.driver.id', $this->deliveryDriverId);
    }

    public function test_retail_dispatch_rejects_inactive_or_non_company_fleet(): void
    {
        $otherUser = User::factory()->create();
        $otherVehicleId = DB::table('vehiculos')->insertGetId([
            'empresa_id' => $otherUser->empresa_id,
            'placa' => 'OTR-001',
            'es_propio' => true,
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $inactiveDriverId = DB::table('conductores')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'nombre_completo' => 'CHOFER INACTIVO',
            'estado' => 'INACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $payload = $this->payload();
        $payload['delivery'] = [
            'vehicle_id' => $otherVehicleId,
            'driver_id' => $inactiveDriverId,
        ];

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'delivery.vehicle_id',
                'delivery.driver_id',
            ]);

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_retail_dispatch_accepts_a_company_vehicle_assigned_to_a_provider(): void
    {
        $providerId = DB::table('terceros')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tipo_documento' => 'NIT',
            'numero_documento' => '900999888',
            'nombre_razon_social' => 'Proveedor con camion asignado',
            'direccion' => 'Direccion de proveedor',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tercero_roles')->insert([
            'tercero_id' => $providerId,
            'rol' => 'PROVEEDOR',
            'created_at' => now(),
        ]);
        $providerVehicleId = DB::table('vehiculos')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'placa' => 'EXT-001',
            'es_propio' => true,
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('proveedor_vehiculos')->insert([
            'proveedor_id' => $providerId,
            'vehiculo_id' => $providerVehicleId,
            'vigente_desde' => today(),
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $payload = $this->payload();
        $payload['delivery']['vehicle_id'] = $providerVehicleId;

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.delivery.vehicle.id', $providerVehicleId)
            ->assertJsonPath('data.delivery.vehicle.plate', 'EXT-001');

        $this->assertDatabaseHas('tickets_despacho', [
            'vehiculo_entrega_id' => $providerVehicleId,
        ]);
    }

    public function test_manual_ticket_price_is_scoped_to_the_ticket_and_does_not_modify_configured_prices(): void
    {
        $priceListCount = DB::table('listas_precios')->count();
        $priceHistoryCount = DB::table('precios_historial')->count();
        $manualPayload = $this->payload();
        $manualPayload['price_overrides'] = [TipoPollo::CHICKEN_DRESSED => 10.25];

        $manualResponse = $this->postJson('/api/v1/despacho-minorista/tickets', $manualPayload)
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 10.25)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'MANUAL')
            ->assertJsonPath('data.prices.POLLO_PELADO.history_id', $this->priceHistoryId)
            ->assertJsonPath('data.weighings.0.price_kg', 10.25)
            ->assertJsonPath('data.weighings.0.price_origin', 'MANUAL')
            ->assertJsonPath('data.weighings.0.tare_weight_kg', 5)
            ->assertJsonPath('data.weighings.0.net_weight_kg', 7)
            ->assertJsonPath('data.totals.amount', 71.75);

        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $manualResponse->json('data.id'),
            'tipo_pollo_id' => $this->typeId,
            'precio_historial_id' => $this->priceHistoryId,
            'precio_kg' => 10.25,
            'origen_precio' => 'MANUAL',
        ]);

        $configuredResponse = $this->postJson(
            '/api/v1/despacho-minorista/tickets',
            $this->payload()
        )
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 8.5)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'CLIENTE')
            ->assertJsonPath('data.prices.POLLO_PELADO.history_id', $this->priceHistoryId)
            ->assertJsonPath('data.weighings.0.price_origin', 'CLIENTE')
            ->assertJsonPath('data.totals.amount', 59.5);

        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $configuredResponse->json('data.id'),
            'tipo_pollo_id' => $this->typeId,
            'precio_historial_id' => $this->priceHistoryId,
            'precio_kg' => 8.5,
            'origen_precio' => 'CLIENTE',
        ]);

        $this->getJson('/api/v1/despacho-minorista/catalogo')
            ->assertOk()
            ->assertJsonPath('data.clients.0.prices.POLLO_PELADO.price_kg', 8.5)
            ->assertJsonPath('data.clients.0.prices.POLLO_PELADO.source', 'CLIENTE');

        $this->assertSame($priceListCount, DB::table('listas_precios')->count());
        $this->assertSame($priceHistoryCount, DB::table('precios_historial')->count());
        $this->assertEquals(
            8.5,
            (float) DB::table('precios_historial')
                ->where('id', $this->priceHistoryId)
                ->value('precio_kg')
        );
    }

    public function test_second_retail_station_applies_the_column_price_without_persisting_it_to_later_tickets(): void
    {
        $generalPriceHistoryId = $this->createGeneralPrice(7.75);
        $priceListCount = DB::table('listas_precios')->count();
        $priceHistoryCount = DB::table('precios_historial')->count();
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $payload['price_overrides'] = [TipoPollo::CHICKEN_DRESSED => 10.25];
        $payload['expected_prices'] = [TipoPollo::CHICKEN_DRESSED => 10.25];

        $manualResponse = $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 10.25)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'MANUAL')
            ->assertJsonPath('data.prices.POLLO_PELADO.history_id', $this->priceHistoryId)
            ->assertJsonPath('data.weighings.0.price_kg', 10.25)
            ->assertJsonPath('data.weighings.0.price_origin', 'MANUAL')
            ->assertJsonPath('data.totals.amount', 71.75);

        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $manualResponse->json('data.id'),
            'tipo_pollo_id' => $this->typeId,
            'precio_historial_id' => $this->priceHistoryId,
            'precio_kg' => 10.25,
            'origen_precio' => 'MANUAL',
        ]);

        $clientPayload = $this->payload();
        $clientPayload['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $clientPayload)
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 8.5)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'CLIENTE')
            ->assertJsonPath('data.prices.POLLO_PELADO.history_id', $this->priceHistoryId)
            ->assertJsonPath('data.totals.amount', 59.5);

        $journeyPayload = $this->payload();
        unset($journeyPayload['client_id'], $journeyPayload['delivery']);
        $journeyPayload['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $journeyPayload['expected_prices'] = [TipoPollo::CHICKEN_DRESSED => 7.75];
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $journeyPayload)
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 7.75)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'GENERAL')
            ->assertJsonPath('data.prices.POLLO_PELADO.history_id', $generalPriceHistoryId)
            ->assertJsonPath('data.totals.amount', 54.25);

        $this->assertSame($priceListCount, DB::table('listas_precios')->count());
        $this->assertSame($priceHistoryCount, DB::table('precios_historial')->count());
        $this->assertEquals(
            8.5,
            (float) DB::table('precios_historial')
                ->where('id', $this->priceHistoryId)
                ->value('precio_kg')
        );
        $this->assertEquals(
            7.75,
            (float) DB::table('precios_historial')
                ->where('id', $generalPriceHistoryId)
                ->value('precio_kg')
        );
    }

    public function test_second_retail_station_rejects_a_column_price_when_the_expected_effective_price_is_stale(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $payload['price_overrides'] = [TipoPollo::CHICKEN_DRESSED => 10.25];
        $payload['expected_prices'] = [TipoPollo::CHICKEN_DRESSED => 8.5];

        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_prices.'.TipoPollo::CHICKEN_DRESSED);

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('ticket_precios', 0);
    }

    public function test_second_retail_station_requires_the_prices_reviewed_on_screen(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        unset($payload['expected_prices']);

        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_prices')
            ->assertJsonPath(
                'errors.expected_prices.0',
                'Los precios de la pantalla están desactualizados. Recarga Despacho minorista 2 antes de grabar.'
            );

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('ticket_precios', 0);
    }

    public function test_manual_ticket_price_is_not_revalued_when_the_client_price_changes(): void
    {
        $manualPayload = $this->payload();
        $manualPayload['price_overrides'] = [TipoPollo::CHICKEN_DRESSED => 10.25];
        $manualTicketId = $this->postJson('/api/v1/despacho-minorista/tickets', $manualPayload)
            ->assertCreated()
            ->json('data.id');
        $configuredTicketId = $this->postJson(
            '/api/v1/despacho-minorista/tickets',
            $this->payload()
        )->assertCreated()->json('data.id');
        $priceListId = (int) DB::table('precios_historial')
            ->where('id', $this->priceHistoryId)
            ->value('lista_precio_id');
        $effectiveAt = now()->addSecond();

        DB::table('precios_historial')
            ->where('id', $this->priceHistoryId)
            ->update(['vigente_hasta' => $effectiveAt]);
        $newHistoryId = DB::table('precios_historial')->insertGetId([
            'lista_precio_id' => $priceListId,
            'tipo_pollo_id' => $this->typeId,
            'precio_kg' => 9.25,
            'vigente_desde' => $effectiveAt,
            'vigente_hasta' => null,
            'motivo_cambio' => 'Cambio de tarifa durante la jornada',
            'reemplaza_precio_id' => $this->priceHistoryId,
            'registrado_por' => $this->user->id,
            'created_at' => now(),
        ]);

        $updated = app(ClientJourneyPriceService::class)->refresh(
            Tercero::query()->findOrFail($this->clientId),
            $this->user->id,
            [TipoPollo::CHICKEN_DRESSED]
        );

        $this->assertSame(1, $updated);
        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $manualTicketId,
            'tipo_pollo_id' => $this->typeId,
            'precio_historial_id' => $this->priceHistoryId,
            'precio_kg' => 10.25,
            'origen_precio' => 'MANUAL',
        ]);
        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $configuredTicketId,
            'tipo_pollo_id' => $this->typeId,
            'precio_historial_id' => $newHistoryId,
            'precio_kg' => 9.25,
            'origen_precio' => 'CLIENTE',
        ]);
    }

    public function test_retail_prices_are_rounded_to_two_decimals_in_catalog_and_ticket(): void
    {
        DB::table('precios_historial')
            ->where('id', $this->priceHistoryId)
            ->update(['precio_kg' => 8.5678]);

        $this->getJson('/api/v1/despacho-minorista/catalogo')
            ->assertOk()
            ->assertJsonPath('data.clients.0.prices.POLLO_PELADO.price_kg', 8.57);

        $response = $this->postJson('/api/v1/despacho-minorista/tickets', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 8.57)
            ->assertJsonPath('data.weighings.0.price_kg', 8.57)
            ->assertJsonPath('data.weighings.0.amount', 59.99)
            ->assertJsonPath('data.totals.amount', 59.99);

        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $response->json('data.id'),
            'precio_kg' => 8.57,
        ]);
    }

    public function test_retail_dispatch_rejects_manual_prices_with_more_than_two_decimals(): void
    {
        $payload = $this->payload();
        $payload['price_overrides'] = [TipoPollo::CHICKEN_DRESSED => 10.251];

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('price_overrides.'.TipoPollo::CHICKEN_DRESSED);

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_lists_with_a_client_keep_their_own_manual_prices(): void
    {
        $first = $this->payload();
        $first['price_overrides'] = [TipoPollo::CHICKEN_DRESSED => '10.25'];
        $second = $this->payload();
        $second['price_overrides'] = [TipoPollo::CHICKEN_DRESSED => 11.75];

        $firstResponse = $this->postJson('/api/v1/despacho-minorista/tickets', $first)
            ->assertCreated()
            ->assertJsonPath('data.client.id', $this->clientId)
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 10.25)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'MANUAL')
            ->assertJsonPath('data.prices.POLLO_PELADO.history_id', $this->priceHistoryId);
        $secondResponse = $this->postJson('/api/v1/despacho-minorista/tickets', $second)
            ->assertCreated()
            ->assertJsonPath('data.client.id', $this->clientId)
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 11.75)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'MANUAL');

        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $firstResponse->json('data.id'),
            'precio_kg' => 10.25,
            'origen_precio' => 'MANUAL',
        ]);
        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $secondResponse->json('data.id'),
            'precio_kg' => 11.75,
            'origen_precio' => 'MANUAL',
        ]);
        $this->assertDatabaseCount('movimientos_javas', 2);
    }

    public function test_client_without_a_specific_price_uses_the_current_general_price(): void
    {
        DB::table('precios_historial')
            ->where('id', $this->priceHistoryId)
            ->update(['vigente_hasta' => now()->subSecond()]);
        $generalHistoryId = $this->createGeneralPrice(7.25);
        $payload = $this->payload();

        $this->getJson('/api/v1/despacho-minorista/catalogo')
            ->assertOk()
            ->assertJsonPath('data.general_prices.POLLO_PELADO.price_kg', 7.25)
            ->assertJsonPath('data.general_prices.POLLO_PELADO.source', 'GENERAL')
            ->assertJsonPath('data.general_prices.POLLO_PELADO.history_id', $generalHistoryId);

        $ticketId = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.client.id', $this->clientId)
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 7.25)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'GENERAL')
            ->assertJsonPath('data.weighings.0.price_kg', 7.25)
            ->assertJsonPath('data.totals.amount', 50.75)
            ->json('data.id');

        $this->assertDatabaseHas('comprobantes', [
            'origen_clave' => "VENTA:TICKET:{$ticketId}",
            'tercero_id' => $this->clientId,
            'total' => 50.75,
            'saldo_pendiente' => 50.75,
            'estado' => 'PENDIENTE',
        ]);
        $this->assertDatabaseCount('pagos', 0);
    }

    public function test_both_retail_stations_reject_payments_during_dispatch_registration(): void
    {
        foreach ([
            '/api/v1/despacho-minorista/tickets',
            '/api/v1/despacho-minorista-2/tickets',
        ] as $endpoint) {
            $payload = $this->payload();
            $payload['weighings'][0]['weight_source'] = 'MANUAL';
            $payload['payments'] = [$this->paymentPayload(59.5)];

            $this->postJson($endpoint, $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('payments')
                ->assertJsonPath(
                    'errors.payments.0',
                    'Los despachos minoristas siempre se registran a crédito. Registra los cobros por separado desde Finanzas.'
                );
        }

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('comprobantes', 0);
        $this->assertDatabaseCount('pagos', 0);
    }

    public function test_both_retail_stations_allow_customer_credit_and_create_a_receivable(): void
    {
        foreach ([
            '/api/v1/despacho-minorista/tickets',
            '/api/v1/despacho-minorista-2/tickets',
        ] as $endpoint) {
            $payload = $this->payload();
            $payload['weighings'][0]['weight_source'] = 'MANUAL';

            $ticketId = $this->postJson($endpoint, $payload)
                ->assertCreated()
                ->assertJsonPath('data.client.id', $this->clientId)
                ->assertJsonPath('data.totals.amount', 59.5)
                ->json('data.id');
            $document = DB::table('comprobantes')
                ->where('origen_clave', "VENTA:TICKET:{$ticketId}")
                ->first();

            $this->assertNotNull($document);
            $this->assertDatabaseHas('comprobantes', [
                'id' => $document->id,
                'tercero_id' => $this->clientId,
                'operacion' => 'VENTA',
                'naturaleza' => 'CARGO',
                'total' => 59.5,
                'saldo_pendiente' => 59.5,
                'estado' => 'PENDIENTE',
            ]);
            $this->assertDatabaseHas('comprobante_tickets', [
                'comprobante_id' => $document->id,
                'ticket_id' => $ticketId,
                'importe_aplicado' => 59.5,
            ]);
        }

        $this->assertDatabaseCount('tickets_despacho', 2);
        $this->assertDatabaseCount('comprobantes', 2);
        $this->assertDatabaseCount('pagos', 0);
        $this->assertDatabaseCount('pago_aplicaciones', 0);
    }

    public function test_financial_report_separates_stations_and_counts_only_the_amount_applied_to_each_ticket(): void
    {
        $this->makeAdministrator($this->user);
        $this->travelTo(now('America/Lima')->setTime(12, 0));
        $company = (int) $this->user->empresa_id;
        $first = $this->payload();
        $first['weighings'][] = [...$first['weighings'][0], 'local_id' => 2];
        $one = $this->postJson('/api/v1/despacho-minorista/tickets', $first)->assertCreated()->json('data');
        $date = $one['operating_date'];

        $second = $this->payload();
        $second['weighings'][0]['weight_source'] = 'MANUAL';
        $two = $this->postJson('/api/v1/despacho-minorista-2/tickets', $second)->assertCreated()->json('data');
        $this->createGeneralPrice(8);
        $public = $this->payload();
        unset($public['client_id'], $public['delivery']);
        $public['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $public['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 8;
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $public)->assertCreated();
        $return = $this->payload();
        unset($return['delivery']);
        $return['operation_type'] = TicketDespacho::OPERATION_RETURN;
        $this->postJson('/api/v1/despacho-minorista/tickets', $return)->assertCreated();

        $this->travel(2)->days();
        $this->postJson('/api/v1/despacho-minorista/tickets', $this->payload())->assertCreated();
        $application = fn (array $ticket, string $amount): array => [
            'comprobante_id' => DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$ticket['id'])->value('id'),
            'lado' => 'CXC', 'importe_aplicado' => $amount,
        ];
        $movements = app(FinancialMovementService::class);
        $payment = $movements->register($company, $this->user, [
            ...$this->paymentPayload('130.00'),
            'tipo' => 'COBRO_CLIENTE', 'cliente_id' => $this->clientId,
            'aplicaciones' => [$application($one, '119.00'), $application($two, '6.25')],
        ]);
        $discount = $movements->register($company, $this->user, [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'DESCUENTO_CLIENTE', 'cliente_id' => $this->clientId,
            'importe' => '3.25', 'observaciones' => 'Descuento de prueba',
            'aplicaciones' => [$application($two, '3.25')],
        ]);

        $reports = app(RetailDispatchReportService::class);
        $report = $reports->build($company, $date, $date);
        $this->assertCount(2, $report['sections']);
        [$sales, $returns] = $report['sections'];
        $this->assertSame([
            'tickets' => 3, 'trays' => 8, 'birds' => 40, 'weight' => '28.000',
            'total' => '234.50', 'discount' => '3.25', 'paid' => '125.25', 'balance' => '106.00',
        ], $sales['totals']);
        $this->assertTrue($returns['is_return']);
        $this->assertSame('59.50', $returns['totals']['balance']);
        $this->assertFalse($report['summaries']->last()['show_net']);
        $this->assertSame('106.00', $report['summaries']->first()['rows']['Total']['net_balance']);
        $this->assertSame('119.00', $sales['modules']['Despacho minorista 1']['totals']['paid']);
        $rows = $sales['modules']['Despacho minorista 2']['rows'];
        $this->assertSame(['PARCIAL', 'PENDIENTE'], $rows->pluck('status')->all());
        $this->assertSame('50.00', $rows[0]['balance']);
        $this->assertSame('6.25', $rows[0]['paid']);
        $this->assertSame(TicketDespacho::PUBLIC_SALE_LABEL, $rows[1]['customer']);
        $this->assertSame(2, $reports->build($company, $date, $date, 2, 'CON_SALDO')['sections']->sole()['totals']['tickets']);
        $this->assertSame('119.00', $reports->build($company, $date, $date, 1, 'PAGADO')['sections']->sole()['totals']['total']);
        $this->assertSame('56.00', $reports->build($company, $date, $date, 2, 'PENDIENTE')['sections']->sole()['totals']['total']);
        $this->assertEmpty($reports->build($company, $date, $date, 1, 'PARCIAL')['sections']);
        $this->assertEmpty($reports->build(User::factory()->create()->empresa_id, $date, $date)['sections']);

        $this->actingAs($this->user, 'web')->get(route('finanzas.reportes.pdf', [
            'type' => 'despachos-minoristas', 'desde' => $date, 'hasta' => $date, 'descargar' => 1,
        ]))->assertOk()->assertDownload("despachos-minoristas-{$date}-{$date}.pdf");

        $movements->void($company, $this->user, $discount['pago_id'], 'Anulación de descuento');
        $movements->void($company, $this->user, $payment['pago_id'], 'Anulación de cobro');
        $restored = $reports->build($company, $date, $date, null, 'PENDIENTE')['sections']->sole()['totals'];
        $this->assertSame('234.50', $restored['balance']);
        $this->assertSame('0.00', $restored['paid']);
        $this->assertSame('0.00', $restored['discount']);
    }

    public function test_retail_pdf_filters_the_selected_client_before_totals_and_separates_anonymous_sales(): void
    {
        $this->makeAdministrator($this->user);
        $this->travelTo(now('America/Lima')->setTime(12, 0));
        $client = Tercero::findOrFail($this->clientId);
        $client->update(['nombre_razon_social' => 'VENTA PUBLICO']);
        $other = $client->replicate();
        $other->numero_documento = '20222222222';
        $other->save();
        $other->roles()->create(['rol' => 'CLIENTE']);

        $one = $this->postJson('/api/v1/despacho-minorista/tickets', $this->payload())->assertCreated()->json('data');
        $second = '/api/v1/despacho-minorista-2/tickets';
        $named = $this->payload();
        $named['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $this->postJson($second, $named)->assertCreated();
        $this->createGeneralPrice(8);
        $public = $this->payload();
        unset($public['client_id'], $public['delivery']);
        $public['weighings'][0]['weight_source'] = 'MANUAL';
        $public['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 8;
        $this->postJson($second, $public)->assertCreated();
        $this->postJson($second, [
            ...$public, 'draft_id' => (string) Str::uuid(), 'client_id' => $other->id, 'delivery' => $named['delivery'],
        ])->assertCreated();

        $this->actingAs($this->user, 'web');
        $query = ['type' => 'despachos-minoristas', 'desde' => $one['operating_date'], 'hasta' => $one['operating_date']];
        view()->composer('reports.pdf', function ($view) use (&$data): void {
            $data = $view->getData()['data'];
        });
        $this->get(route('finanzas.reportes.pdf', [...$query, 'modulo' => 2, 'cliente_id' => '']))->assertOk();
        $this->assertSame(3, $data['sections']->sole()['totals']['tickets']);
        $this->assertSame('171.50', $data['sections']->sole()['totals']['total']);

        $this->get(route('finanzas.reportes.pdf', [...$query, 'cliente_id' => $client->id]))->assertOk();
        $this->assertCount(2, $data['sections']->sole()['modules']);
        $this->assertSame('119.00', $data['sections']->sole()['totals']['total']);
        $this->assertEmpty($data['public_balances']);

        $this->get(route('finanzas.reportes.pdf', [
            ...$query, 'modulo' => 2, 'cliente_id' => $client->id, 'producto_id' => [$this->typeId],
            'estado_pago' => 'CON_SALDO', 'descargar' => 1,
        ]))->assertOk()->assertDownload();
        $this->assertSame('Con saldo · VENTA PUBLICO', $data['filter']);
        $this->assertSame(1, $data['sections']->sole()['totals']['tickets']);
        $this->assertSame('59.50', $data['sections']->sole()['totals']['balance']);

        $this->get(route('finanzas.reportes.pdf', [...$query, 'modulo' => 2, 'cliente_id' => 'publico-2']))->assertOk();
        $this->assertSame(1, $data['sections']->sole()['totals']['tickets']);
        $this->assertSame('56.00', $data['sections']->sole()['totals']['total']);
        $this->assertSame('56.00', $data['public_balances']['PEN']['balance']);
    }

    public function test_public_retail_two_has_its_own_statement_and_never_credits_the_regular_customer(): void
    {
        $this->makeAdministrator($this->user);
        $this->travelTo(now('America/Lima')->setTime(12, 0));
        $company = (int) $this->user->empresa_id;
        DB::table('terceros')->where('id', $this->clientId)->update(['nombre_razon_social' => 'VENTA PUBLICO']);
        $one = $this->postJson('/api/v1/despacho-minorista/tickets', $this->payload())->assertCreated()->json('data');
        $named = $this->payload();
        $named['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $named)->assertCreated();
        $this->createGeneralPrice(8);
        $public = $this->payload();
        unset($public['client_id'], $public['delivery']);
        $public['weighings'][0]['weight_source'] = 'MANUAL';
        $public['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 8;
        $two = $this->postJson('/api/v1/despacho-minorista-2/tickets', $public)->assertCreated()->json('data');
        $date = $two['operating_date'];
        $doc = DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$two['id'])->value('id');
        $this->getJson('/api/v1/finanzas/catalogo')->assertOk()
            ->assertJsonFragment(['venta_publico' => true]);
        $portfolio = '/api/v1/finanzas/cartera?lado=CXC&estacion_minorista=2&cuenta_cliente=GENERAL';
        $this->getJson($portfolio)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $doc)->assertJsonPath('resumen.saldo_publico', '56.00');
        $this->getJson($portfolio.'&cliente_id='.$this->clientId)->assertUnprocessable();
        $endpoint = '/api/v1/finanzas/movimientos';
        $this->postJson($endpoint, [
            ...$this->paymentPayload('19.00'), 'tipo' => 'COBRO_CLIENTE', 'cliente_id' => $this->clientId,
        ])->assertCreated()->assertJsonPath('data.estacion_minorista', 1);
        $payment = [
            ...$this->paymentPayload('32.30'), 'tipo' => 'COBRO_MINORISTA', 'estacion_minorista' => 2,
            'aplicaciones' => [['comprobante_id' => $doc, 'lado' => 'CXC', 'importe_aplicado' => '20.00']],
        ];
        $this->postJson($endpoint, [...$payment, 'cliente_id' => $this->clientId])->assertUnprocessable();
        $this->postJson($endpoint, [...$payment, 'estacion_minorista' => 1])->assertUnprocessable();
        $this->postJson($endpoint, [...$payment, 'estacion_minorista' => 3])->assertUnprocessable();
        $this->postJson($endpoint, [...$payment, 'aplicaciones' => [[
            'comprobante_id' => DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$one['id'])->value('id'),
            'lado' => 'CXC', 'importe_aplicado' => '1.00',
        ]]])->assertUnprocessable();
        $id = $this->postJson($endpoint, $payment)->assertCreated()
            ->assertJsonPath('data.cliente', null)->assertJsonPath('data.estacion_minorista', 2)
            ->assertJsonPath('data.cuenta_cliente', 'GENERAL')->json('data.id');
        $this->postJson($endpoint, $payment)->assertOk()->assertJsonPath('meta.idempotent', true);
        $this->postJson($endpoint, [...$payment, 'estacion_minorista' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');
        $this->getJson($portfolio)->assertOk()->assertJsonPath('resumen.saldo_neto', '36.00')
            ->assertJsonPath('resumen.saldo_publico', '23.70');
        $reports = app(ReportDataService::class);
        $this->assertEquals(100, $reports->customerStatement($company, $this->clientId, $date, $date)['balance']);
        $statement = $reports->publicRetailStatement($company, $date, $date, 'PEN', [$this->typeId]);
        $this->assertCount(2, $statement['rows']);
        $this->assertEquals(23.70, $statement['balance']);
        $this->assertEmpty($reports->publicRetailStatement($company, $date, $date, 'USD')['rows']);
        $this->assertEmpty($reports->publicRetailStatement(User::factory()->create()->empresa_id, $date, $date, 'PEN')['rows']);
        $dispatches = app(RetailDispatchReportService::class);
        $report = $dispatches->build($company, $date, $date, onlyPublicTwo: true);
        $this->assertSame(1, $report['sections']->sole()['totals']['tickets']);
        $this->assertSame('20.00', $report['sections']->sole()['totals']['paid']);
        $this->assertSame(['opening' => '0.00', 'sales' => '56.00', 'payments' => '32.30', 'balance' => '23.70'],
            $report['public_balances']['PEN']);
        $summary = $report['summaries']->sole()['rows']->sole();
        $this->assertSame('36.00', $summary['balance']);
        $this->assertSame('12.30', $summary['unapplied']);
        $this->assertSame('23.70', $summary['net_balance']);

        $modules = $dispatches->build($company, $date, $date)['summaries']->sole()['rows'];
        $this->assertSame(['19.00', '12.30', '31.30'], $modules->pluck('unapplied')->all());
        $this->assertSame([
            'Despacho minorista 1' => '40.50', 'Despacho minorista 2' => '83.20', 'Total' => '123.70',
        ], $modules->map(fn ($row) => $row['net_balance'])->all());
        $this->assertSame('20.00', $modules['Total']['paid']);
        $namedOnly = $dispatches->build($company, $date, $date, clientId: $this->clientId)['summaries']->sole()['rows'];
        $this->assertSame(['19.00', '0.00', '19.00'], $namedOnly->pluck('unapplied')->all());
        $this->assertSame('100.00', $namedOnly['Total']['net_balance']);
        $pending = $dispatches->build($company, $date, $date, status: 'CON_SALDO', onlyPublicTwo: true)['summaries']->sole();
        $this->assertFalse($pending['show_net']);
        $this->assertArrayNotHasKey('unapplied', $pending['rows']->sole());
        $this->assertSame('36.00', $pending['rows']->sole()['balance']);
        $this->travel(1)->day();
        $this->postJson($endpoint, [
            ...$this->paymentPayload('25.00'), 'tipo' => 'COBRO_MINORISTA', 'estacion_minorista' => 2,
        ])->assertCreated();
        $tomorrow = now('America/Lima')->toDateString();
        $this->assertSame(['opening' => '23.70', 'sales' => '0.00', 'payments' => '25.00', 'balance' => '-1.30'],
            app(RetailPublicSale::class)->balances($company, null, $tomorrow, $tomorrow)['PEN']);
        $this->getJson($portfolio)->assertOk()->assertJsonPath('resumen.saldo_publico', '-1.30');
        app(FinancialMovementService::class)->void($company, $this->user, $id, 'Corregir el cobro');
        $this->assertDatabaseHas('pagos', ['reversa_de_pago_id' => $id, 'estacion_minorista' => 2]);
        $voided = $dispatches->build($company, $date, $date, onlyPublicTwo: true)['summaries']->sole()['rows']->sole();
        $this->assertSame('0.00', $voided['unapplied']);
        $this->assertSame('56.00', $voided['net_balance']);
        $this->getJson($portfolio)->assertOk()->assertJsonPath('resumen.saldo_publico', '31.00')
            ->assertJsonPath('resumen.saldo_neto', '56.00');
        $this->assertEquals(100, $reports->customerStatement($company, $this->clientId, $date, $tomorrow)['balance']);

        $this->actingAs($this->user, 'web');
        $dates = ['desde' => $date, 'hasta' => $tomorrow];
        $this->get(route('finanzas.reportes.pdf', ['type' => 'despachos-minoristas', 'modulo' => 'publico-2', ...$dates]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('finanzas.reportes.pdf', ['type' => 'estado-cliente', 'cliente_id' => 'publico-2', ...$dates]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('finanzas.reportes.imagen', [
            'type' => 'estado-cliente', 'cliente_id' => 'publico-2', 'moneda' => 'PEN', ...$dates,
        ]))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_retail_summary_excludes_amounts_applied_to_earlier_tickets_and_separates_currencies(): void
    {
        $this->makeAdministrator($this->user);
        $this->travelTo(now('America/Lima')->setTime(12, 0));
        $company = (int) $this->user->empresa_id;
        $this->createGeneralPrice(8);
        $public = $this->payload();
        unset($public['client_id'], $public['delivery']);
        $public['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $public['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 8;
        $ticket = $this->postJson('/api/v1/despacho-minorista-2/tickets', $public)->assertCreated()->json('data');
        $doc = DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$ticket['id'])->value('id');
        $this->travel(1)->day();
        $date = now('America/Lima')->toDateString();
        $movements = app(FinancialMovementService::class);
        $movements->register($company, $this->user, [
            ...$this->paymentPayload('25.40'), 'tipo' => 'COBRO_MINORISTA', 'estacion_minorista' => 2,
            'aplicaciones' => [['comprobante_id' => $doc, 'lado' => 'CXC', 'importe_aplicado' => '20.20']],
        ]);
        $usd = DB::table('cuentas_financieras')->insertGetId([
            'entidad_financiera_id' => DB::table('cuentas_financieras')->where('id', $this->cashAccountId)->value('entidad_financiera_id'),
            'tipo' => 'CAJA', 'alias' => 'Caja dólares', 'moneda' => 'USD', 'estado' => 'ACTIVO',
            'created_by' => $this->user->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $movements->register($company, $this->user, [
            ...$this->paymentPayload('8.50'), 'tipo' => 'COBRO_MINORISTA', 'estacion_minorista' => 2,
            'moneda' => 'USD', 'cuenta_destino_id' => $usd,
        ]);

        $reports = app(RetailDispatchReportService::class);
        $today = $reports->build($company, $date, $date, 2);
        $this->assertEmpty($today['sections']);
        $byCurrency = $today['summaries']->keyBy('currency');
        $this->assertSame('-5.20', $byCurrency['PEN']['rows']->sole()['net_balance']);
        $this->assertSame('-8.50', $byCurrency['USD']['rows']->sole()['net_balance']);
        $this->assertSame('30.60', $today['public_balances']['PEN']['balance']);
        $this->assertEmpty($reports->build($company, $date, $date, 1)['summaries']);
        $this->assertEmpty($reports->build(User::factory()->create()->empresa_id, $date, $date)['summaries']);
        $oldDate = $ticket['operating_date'];
        $old = $reports->build($company, $oldDate, $oldDate)['summaries']->sole()['rows']->sole();
        $this->assertSame('20.20', $old['paid']);
        $this->assertSame('0.00', $old['unapplied']);
        $this->assertSame('35.80', $old['net_balance']);
    }

    public function test_public_retail_two_only_uses_the_applied_part_of_a_legacy_anonymous_payment(): void
    {
        $this->makeAdministrator($this->user);
        $this->travelTo(now('America/Lima')->setTime(12, 0));
        $company = (int) $this->user->empresa_id;
        $this->createGeneralPrice(8);
        $public = $this->payload();
        unset($public['client_id'], $public['delivery']);
        $public['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $public['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 8;
        $ticket = $this->postJson('/api/v1/despacho-minorista-2/tickets', $public)->assertCreated()->json('data');
        $doc = DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$ticket['id'])->value('id');
        $id = app(FinancialMovementService::class)->register($company, $this->user, [
            ...$this->paymentPayload('10.00'), 'tipo' => 'COBRO_MINORISTA',
            'aplicaciones' => [['comprobante_id' => $doc, 'lado' => 'CXC', 'importe_aplicado' => '6.80']],
        ])['pago_id'];
        $before = DB::table('pagos')->where('id', $id)->first();
        $this->assertNull($before->estacion_minorista);
        $this->assertSame('49.20', app(RetailPublicSale::class)->balances($company, 'GENERAL')['PEN']['balance']);
        $date = $ticket['operating_date'];
        $this->assertEquals(49.20, app(ReportDataService::class)->publicRetailStatement($company, $date, $date, 'PEN')['balance']);
        $summary = app(RetailDispatchReportService::class)->build($company, $date, $date)['summaries']->sole()['rows']->sole();
        $this->assertSame('6.80', $summary['paid']);
        $this->assertSame('0.00', $summary['unapplied']);
        $this->assertSame('49.20', $summary['net_balance']);
        $this->assertEquals($before, DB::table('pagos')->where('id', $id)->first());
    }

    public function test_public_retail_two_keeps_turkey_balances_separate_after_a_general_payment_on_a_mixed_ticket(): void
    {
        $this->makeAdministrator($this->user);
        $this->travelTo(now('America/Lima')->setTime(12, 0));
        $company = (int) $this->user->empresa_id;
        $turkey = (int) TipoPollo::where('codigo', TipoPollo::TURKEY)->value('id');
        $price = $this->createGeneralPrice(8);
        DB::table('precios_historial')->insert([
            'lista_precio_id' => DB::table('precios_historial')->where('id', $price)->value('lista_precio_id'),
            'tipo_pollo_id' => $turkey, 'precio_kg' => 10, 'vigente_desde' => now()->subMinute(),
            'registrado_por' => $this->user->id, 'created_at' => now(),
        ]);
        $chicken = $this->payload();
        unset($chicken['client_id'], $chicken['delivery']);
        $chicken['weighings'][0]['weight_source'] = Balanza::CODE_RETAIL_2;
        $chicken['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 8;
        $mixed = $chicken;
        $mixed['expected_prices'][TipoPollo::TURKEY] = 10;
        $mixed['weighings'][] = [
            ...$chicken['weighings'][0], 'local_id' => 2, 'chicken_type_code' => TipoPollo::TURKEY,
            'adjustment_code' => AjustePesoMinorista::TURKEY, 'tray_type_code' => 'JABA_PAVO_9KG',
            'birds_per_tray' => 1, 'tray_count' => 1,
        ];
        $endpoint = '/api/v1/despacho-minorista-2/tickets';
        $ticket = $this->postJson($endpoint, $mixed)->assertCreated()->json('data');
        $date = $ticket['operating_date'];
        $document = DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$ticket['id'])->value('id');
        $movements = app(FinancialMovementService::class);
        $collect = fn (string $amount, ?string $account, bool $apply = true) => $movements->register($company, $this->user, [
            ...$this->paymentPayload($amount), 'tipo' => 'COBRO_MINORISTA',
            'estacion_minorista' => $account ? 2 : null, 'cuenta_cliente' => $account,
            'aplicaciones' => $apply ? [[
                'comprobante_id' => $document, 'lado' => 'CXC', 'importe_aplicado' => $amount,
            ]] : [],
        ]);

        // El pollo queda cubierto. El cobro sin cuenta solo puede cubrir pavo.
        $collect('56.00', 'GENERAL');
        $collect('50.00', null);
        $reports = app(RetailDispatchReportService::class);
        $pavo = $reports->build($company, $date, $date, 2, null, [$turkey], true);
        $this->assertSame([
            'opening' => '0.00', 'sales' => '95.00', 'payments' => '50.00', 'balance' => '45.00',
        ], $pavo['public_balances']['PEN']);
        $this->assertSame('45.00', $pavo['sections']->sole()['totals']['balance']);
        $general = $reports->build($company, $date, $date, 2, null, [$this->typeId], true);
        $this->assertSame('0.00', $general['public_balances']['PEN']['balance']);
        $this->assertSame('56.00', $general['sections']->sole()['totals']['paid']);
        $this->assertSame('45.00', $reports->build($company, $date, $date, 2)['public_balances']['PEN']['balance']);
        $this->assertEquals(45, app(ReportDataService::class)->publicRetailStatement($company, $date, $date, 'PEN', [$turkey])['balance']);

        $this->travel(1)->day();
        $chicken['draft_id'] = (string) Str::uuid();
        $chicken['weighings'][0]['weighed_at'] = now('America/Lima')->subMinute()->toIso8601String();
        $next = $this->postJson($endpoint, $chicken)->assertCreated()->json('data.operating_date');
        $collect('11.00', 'GENERAL', false);
        // Caja debe abonar a la misma cuenta Pavo que se usa en Finanzas y en el PDF.
        Tercero::findOrFail($this->clientId)->update(['nombre_razon_social' => 'VENTA PUBLICO']);
        $this->postJson('/api/v1/finanzas/caja-efectivo', [
            'idempotency_key' => (string) Str::uuid(), 'caja_id' => $this->cashAccountId,
            'direccion' => 'INGRESO', 'contraparte_tipo' => 'CLIENTE', 'cliente_id' => $this->clientId,
            'estacion_minorista' => 2, 'cuenta_cliente' => 'PAVO', 'importe' => '5.00',
            'fecha_hora' => $next.'T12:00', 'detalle' => 'Cobro de pavo en efectivo',
        ])->assertCreated()->assertJsonPath('data.cuenta_cliente', 'PAVO');
        $this->actingAs($this->user, 'web');
        view()->composer('reports.pdf', function ($view) use (&$data): void {
            $data = $view->getData()['data'];
        });
        $this->get(route('finanzas.reportes.pdf', [
            'type' => 'despachos-minoristas', 'modulo' => 2, 'cliente_id' => 'publico-2',
            'producto_id' => [$turkey], 'desde' => $next, 'hasta' => $next,
        ]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertEmpty($data['sections']);
        $this->assertSame([
            'opening' => '45.00', 'sales' => '0.00', 'payments' => '5.00', 'balance' => '40.00',
        ], $data['public_balances']['PEN']);
        $cash = $data['summaries']->sole()['rows']->sole();
        $this->assertSame(0, $cash['tickets']);
        $this->assertSame('5.00', $cash['unapplied']);
        $this->assertSame('-5.00', $cash['net_balance']);
        $turkeySummary = $reports->build($company, $date, $next, 2, null, [$turkey])['summaries']->sole()['rows']->sole();
        $this->assertSame('50.00', $turkeySummary['paid']);
        $this->assertSame('5.00', $turkeySummary['unapplied']);
        $this->assertSame('40.00', $turkeySummary['net_balance']);
        $chickenSummary = $reports->build($company, $date, $next, 2, null, [$this->typeId])['summaries']->sole()['rows']->sole();
        $this->assertSame('11.00', $chickenSummary['unapplied']);
        $this->assertSame('45.00', $chickenSummary['net_balance']);
        $both = $reports->build($company, $date, $next, 2)['summaries']->sole()['rows']->sole();
        $this->assertSame('16.00', $both['unapplied']);
        $this->assertSame('85.00', $both['net_balance']);

        // El saldo de pollo queda abierto y solo se suma al consolidar ambas cuentas.
        $later = now('America/Lima')->addDay()->toDateString();
        $opening = fn (array $products) => $reports->build($company, $later, $later, 2, null, $products)['public_balances']['PEN']['opening'];
        $this->assertSame('40.00', $opening([$turkey]));
        $this->assertSame('45.00', $opening([$this->typeId]));
        $this->assertSame('85.00', $opening([$turkey, $this->typeId]));
    }

    public function test_retail_report_groups_products_by_ticket_in_their_operating_day_and_omits_voids(): void
    {
        $this->makeAdministrator($this->user);
        $this->travelTo(now('America/Lima')->setTime(21, 10));
        $company = (int) $this->user->empresa_id;
        $today = today('America/Lima');
        $date = $today->copy()->addDay()->toDateString();
        DB::table('precios_historial')->insert([
            'lista_precio_id' => DB::table('precios_historial')->where('id', $this->priceHistoryId)->value('lista_precio_id'),
            'tipo_pollo_id' => TipoPollo::where('codigo', TipoPollo::TURKEY)->value('id'),
            'precio_kg' => 10, 'vigente_desde' => now()->subMinute(),
            'registrado_por' => $this->user->id, 'created_at' => now(),
        ]);
        $payload = $this->payload();
        $payload['weighings'][] = [
            ...$payload['weighings'][0],
            'local_id' => 2,
            'chicken_type_code' => TipoPollo::TURKEY,
            'adjustment_code' => AjustePesoMinorista::TURKEY,
            'tray_type_code' => 'JABA_PAVO_9KG',
            'birds_per_tray' => 1,
            'tray_count' => 1,
        ];
        $ticket = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()->assertJsonPath('data.operating_date', $date)->json('data');
        $voidedId = $this->postJson('/api/v1/despacho-minorista/tickets', $this->payload())->assertCreated()->json('data.id');
        app(DispatchTicketVoidService::class)->void($company, $this->branchId, $this->user, $voidedId, 'Duplicado');

        $reports = app(RetailDispatchReportService::class);
        $this->assertEmpty($reports->build($company, $today->toDateString(), $today->toDateString())['sections']);
        $section = $reports->build($company, $date, $date)['sections']->sole();
        $row = $section['modules']->sole()['rows']->sole();
        $this->assertSame($ticket['code'], $row['ticket']);
        $this->assertSame(['Pollo pelado' => '7.000', 'Pavo' => '9.500'], $row['products']->pluck('weight', 'name')->all());
        $this->assertSame('16.500', $section['totals']['weight']);
        $this->assertSame('154.50', $section['totals']['balance']);

        $turkey = (int) TipoPollo::where('codigo', TipoPollo::TURKEY)->value('id');
        $sales = app(ReportDataService::class)->salesByCustomer($company, $date, $date, $turkey);
        $this->assertSame('Pavo', $sales['rows']->sole()['product']);
        $this->assertSame(9.5, $sales['totals']['net_weight']);
        $this->assertSame(95.0, $sales['totals']['amount']);
        $this->assertSame(1, $sales['totals']['birds']);

        $movements = app(FinancialMovementService::class);
        $documentId = DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$ticket['id'])->value('id');
        $payment = $movements->register($company, $this->user, [
            ...$this->paymentPayload('50.00'),
            'tipo' => 'COBRO_CLIENTE', 'cliente_id' => $this->clientId, 'cuenta_cliente' => 'PAVO',
            'aplicaciones' => [[
                'comprobante_id' => $documentId, 'lado' => 'CXC', 'importe_aplicado' => '50.00',
            ]],
        ]);
        $filtered = $reports->build($company, $date, $date, 1, 'PARCIAL', $turkey)['sections']->sole();
        $this->assertSame(['Pavo'], $filtered['modules']->sole()['rows']->sole()['products']->pluck('name')->all());
        $this->assertSame([
            'tickets' => 1, 'trays' => 1, 'birds' => 1, 'weight' => '9.500',
            'product_amount' => '95.00', 'total' => '95.00', 'discount' => '0.00', 'paid' => '50.00', 'balance' => '45.00',
        ], $filtered['totals']);
        $other = $reports->build($company, $date, $date, 1, 'PENDIENTE', $this->typeId)['sections']->sole();
        $this->assertSame('59.50', $other['totals']['balance']);
        $this->assertSame('0.00', $other['totals']['paid']);
        $this->assertEmpty($reports->build($company, $date, $date, 1, 'PARCIAL', $this->typeId)['sections']);
        $this->assertEmpty($reports->build($company, $date, $date, 2, null, $turkey)['sections']);
        $this->assertEmpty($reports->build($company, $date, $date, 1, 'PAGADO', $turkey)['sections']);
        $products = [$turkey, $this->typeId];
        $combined = $reports->build($company, $date, $date, 1, 'PARCIAL', $products)['sections']->sole();
        $this->assertCount(2, $combined['modules']->sole()['rows']->sole()['products']);
        $this->assertSame(1, $combined['totals']['tickets']);
        $this->assertSame('16.500', $combined['totals']['weight']);
        $this->assertSame('154.50', $combined['totals']['product_amount']);
        $this->assertSame('50.00', $combined['totals']['paid']);
        $this->assertSame('104.50', $combined['totals']['balance']);
        $sales = app(ReportDataService::class)->salesByCustomer($company, $date, $date, $products);
        $this->assertEqualsCanonicalizing($products, $sales['rows']->pluck('product_id')->all());
        $this->assertSame(154.5, $sales['totals']['amount']);

        $this->actingAs($this->user, 'web');
        $filters = ['desde' => $date, 'hasta' => $date, 'producto_id' => $turkey, 'descargar' => 1];
        $this->get(route('finanzas.reportes.pdf', [
            ...$filters, 'type' => 'despachos-minoristas', 'modulo' => 1, 'estado_pago' => 'PARCIAL',
        ]))->assertOk()->assertDownload("despachos-minoristas-1-parcial-pavo-{$date}-{$date}.pdf");
        $this->get(route('finanzas.reportes.pdf', [...$filters, 'type' => 'ventas-clientes']))
            ->assertOk()->assertDownload("ventas-clientes-pavo-{$date}-{$date}.pdf");
        $this->get(route('finanzas.reportes.imagen', [...$filters, 'type' => 'ventas-clientes']))
            ->assertOk()->assertDownload("ventas-clientes-pavo-{$date}-{$date}.png");
        $filters['producto_id'] = $products;
        foreach (['despachos-minoristas', 'ventas-clientes'] as $type) {
            $this->get(route('finanzas.reportes.pdf', [...$filters, 'type' => $type]))
                ->assertOk()->assertDownload("{$type}-pavo-pollo-pelado-{$date}-{$date}.pdf");
        }
        $this->get(route('finanzas.reportes.imagen', [...$filters, 'type' => 'ventas-clientes']))
            ->assertOk()->assertDownload("ventas-clientes-pavo-pollo-pelado-{$date}-{$date}.png");
        $discount = $movements->register($company, $this->user, [
            'idempotency_key' => (string) Str::uuid(), 'tipo' => 'DESCUENTO_CLIENTE', 'cliente_id' => $this->clientId,
            'cuenta_cliente' => 'PAVO', 'importe' => '45.00', 'observaciones' => 'Descuento exclusivo de pavo',
            'aplicaciones' => [['comprobante_id' => $documentId, 'lado' => 'CXC', 'importe_aplicado' => '45.00']],
        ]);
        $settled = $reports->build($company, $date, $date, 1, 'PAGADO', [$turkey])['sections']->sole();
        $this->assertSame('PAGADO', $settled['modules']->sole()['rows']->sole()['status']);
        $this->assertSame('50.00', $settled['totals']['paid']);
        $this->assertSame('45.00', $settled['totals']['discount']);
        $this->assertSame('0.00', $settled['totals']['balance']);
        $this->assertEmpty($reports->build($company, $date, $date, 1, 'CON_SALDO', [$turkey])['sections']);
        $this->assertSame($other['totals'], $reports->build($company, $date, $date, 1, 'PENDIENTE', [$this->typeId])['sections']->sole()['totals']);
        $this->assertSame('59.50', $reports->build($company, $date, $date, 1, 'PARCIAL')['sections']->sole()['totals']['balance']);
        $movements->void($company, $this->user, $discount['pago_id'], 'Anulación de descuento');
        $movements->void($company, $this->user, $payment['pago_id'], 'Anulación de cobro');
        $this->assertSame('95.00', $reports->build($company, $date, $date, 1, 'PENDIENTE', [$turkey])['sections']->sole()['totals']['balance']);

        // Una pesada de pavo sin importe identificado no cuenta como una venta de pavo pagada.
        DB::table('comprobante_detalles')->where('comprobante_id', $documentId)->where('tipo_pollo_id', $turkey)
            ->update(['tipo_pollo_id' => null]);
        $unpriced = $reports->build($company, $date, $date, 1, null, [$turkey])['sections']->sole()['modules']->sole()['rows']->sole();
        $this->assertNull($unpriced['paid']);
        $this->assertNull($unpriced['status']);
        $this->assertEmpty($reports->build($company, $date, $date, 1, 'PAGADO', [$turkey])['sections']);

        // Un ticket histórico sin comprobante sigue siendo una salida, sin atribuirle un pago.
        DB::table('comprobantes')->where('origen_clave', 'VENTA:TICKET:'.$ticket['id'])->update(['estado' => 'ANULADO']);
        $unlinked = $reports->build($company, $date, $date)['sections']->sole()['modules']->sole()['rows']->sole();
        $this->assertNull($unlinked['status']);
        $this->assertNull($unlinked['paid']);
        $this->assertNull($unlinked['balance']);
        $this->assertNull($reports->build($company, $date, $date, 1, null, $turkey)['sections']->sole()['totals']['product_amount']);
        $this->assertEmpty($reports->build($company, $date, $date, 1, 'CON_SALDO')['sections']);
    }

    public function test_only_second_retail_station_can_register_a_public_sale_without_a_client(): void
    {
        $firstStationPayload = $this->payload();
        unset($firstStationPayload['client_id']);
        $firstStationPayload['weighings'][0]['weight_source'] = 'MANUAL';

        $this->postJson('/api/v1/despacho-minorista/tickets', $firstStationPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('client_id')
            ->assertJsonPath(
                'errors.client_id.0',
                'Selecciona un cliente antes de registrar el ticket.'
            );

        $generalPriceHistoryId = $this->createGeneralPrice(8);
        $secondStationPayload = $this->payload();
        unset($secondStationPayload['client_id'], $secondStationPayload['delivery']);
        $secondStationPayload['weighings'][0]['weight_source'] = 'MANUAL';
        $secondStationPayload['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 8;

        $ticketId = $this->postJson('/api/v1/despacho-minorista-2/tickets', $secondStationPayload)
            ->assertCreated()
            ->assertJsonPath('data.client', null)
            ->assertJsonPath('data.customer_type', 'VENTA_PUBLICO')
            ->assertJsonPath('data.customer_label', TicketDespacho::PUBLIC_SALE_LABEL)
            ->assertJsonPath('data.delivery', null)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'GENERAL')
            ->assertJsonPath('data.prices.POLLO_PELADO.history_id', $generalPriceHistoryId)
            ->json('data.id');

        $this->assertDatabaseHas('tickets_despacho', [
            'id' => $ticketId,
            'cliente_destino_id' => null,
            'vehiculo_entrega_id' => null,
            'conductor_entrega_id' => null,
            'asignacion_transporte_posterior' => false,
            'observaciones' => TicketDespacho::PUBLIC_SALE_LABEL,
        ]);
        $this->assertDatabaseHas('comprobantes', [
            'tercero_id' => null,
            'contraparte_nombre_snapshot' => TicketDespacho::PUBLIC_SALE_LABEL,
            'operacion' => 'VENTA',
            'naturaleza' => 'CARGO',
            'estado' => 'PENDIENTE',
        ]);
        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('comprobantes', 1);
        $this->assertDatabaseCount('movimientos_javas', 0);
        $this->assertDatabaseCount('pagos', 0);
        $this->assertDatabaseCount('pago_aplicaciones', 0);
    }

    public function test_second_retail_station_uses_the_updated_journey_price_for_processed_chicken(): void
    {
        $processedTypeId = DB::table('tipos_pollo')->insertGetId([
            'codigo' => TipoPollo::CHICKEN_PROCESSED,
            'nombre' => 'Pollo beneficiado',
            'permite_despacho' => true,
            'estado' => TipoPollo::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->putJson('/api/v1/operacion/precios-jornada', [
            'global_prices' => [
                TipoPollo::CHICKEN_PROCESSED => 11.25,
            ],
            'expected_prices' => [
                TipoPollo::CHICKEN_PROCESSED => null,
            ],
        ])
            ->assertOk()
            ->assertJsonPath('data.global_prices.POLLO_BENEFICIADO', 11.25);

        $catalogPriceHistoryId = $this->getJson('/api/v1/despacho-minorista-2/catalogo')
            ->assertOk()
            ->assertJsonPath('data.general_prices.POLLO_BENEFICIADO.price_kg', 11.25)
            ->assertJsonPath('data.general_prices.POLLO_BENEFICIADO.source', 'GENERAL')
            ->json('data.general_prices.POLLO_BENEFICIADO.history_id');

        $payload = $this->payload();
        unset($payload['client_id'], $payload['delivery']);
        $payload['weighings'][0]['chicken_type_code'] = TipoPollo::CHICKEN_PROCESSED;
        $payload['weighings'][0]['weight_source'] = 'MANUAL';
        $payload['expected_prices'] = [TipoPollo::CHICKEN_PROCESSED => 11.25];

        $ticketId = $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_BENEFICIADO.price_kg', 11.25)
            ->assertJsonPath('data.prices.POLLO_BENEFICIADO.source', 'GENERAL')
            ->assertJsonPath('data.prices.POLLO_BENEFICIADO.history_id', $catalogPriceHistoryId)
            ->assertJsonPath('data.weighings.0.chicken_type_code', TipoPollo::CHICKEN_PROCESSED)
            ->assertJsonPath('data.weighings.0.adjustment.additional_grams', 0)
            ->assertJsonPath('data.weighings.0.price_kg', 11.25)
            ->assertJsonPath('data.weighings.0.price_origin', 'GENERAL')
            ->assertJsonPath('data.weighings.0.amount', 78.75)
            ->assertJsonPath('data.totals.amount', 78.75)
            ->json('data.id');

        $this->assertDatabaseHas('ticket_precios', [
            'ticket_id' => $ticketId,
            'tipo_pollo_id' => $processedTypeId,
            'precio_historial_id' => $catalogPriceHistoryId,
            'precio_kg' => 11.25,
            'origen_precio' => 'GENERAL',
        ]);
        $this->assertDatabaseMissing('ticket_precios', [
            'ticket_id' => $ticketId,
            'origen_precio' => 'MANUAL',
        ]);
    }

    public function test_second_retail_station_rejects_a_ticket_when_the_reviewed_price_changed(): void
    {
        $this->putJson('/api/v1/operacion/precios-jornada', [
            'global_prices' => [
                TipoPollo::CHICKEN_DRESSED => 9,
            ],
            'expected_prices' => [
                TipoPollo::CHICKEN_DRESSED => null,
            ],
        ])->assertOk();

        $payload = $this->payload();
        unset($payload['client_id'], $payload['delivery']);
        $payload['weighings'][0]['weight_source'] = 'MANUAL';
        $payload['expected_prices'] = [TipoPollo::CHICKEN_DRESSED => 9];

        $this->putJson('/api/v1/operacion/precios-jornada', [
            'global_prices' => [
                TipoPollo::CHICKEN_DRESSED => 9.5,
            ],
            'expected_prices' => [
                TipoPollo::CHICKEN_DRESSED => 9,
            ],
        ])->assertOk();

        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_prices.'.TipoPollo::CHICKEN_DRESSED)
            ->assertJsonFragment([
                'El precio de Pollo pelado cambió en otra estación. Revisa el nuevo total antes de grabar.',
            ]);
        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('ticket_precios', 0);

        $payload['expected_prices'][TipoPollo::CHICKEN_DRESSED] = 9.5;
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.prices.POLLO_PELADO.price_kg', 9.5)
            ->assertJsonPath('data.prices.POLLO_PELADO.source', 'GENERAL');
    }

    public function test_second_retail_station_reports_a_removed_client_price_as_a_price_conflict(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = 'MANUAL';

        DB::table('precios_historial')
            ->where('id', $this->priceHistoryId)
            ->update(['vigente_hasta' => now()]);

        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expected_prices.'.TipoPollo::CHICKEN_DRESSED)
            ->assertJsonFragment([
                'El precio de Pollo pelado ya no está vigente. Revisa los precios antes de grabar.',
            ]);

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('ticket_precios', 0);
    }

    public function test_dispatch_payment_rejection_is_atomic(): void
    {
        $payload = $this->payload();
        $payload['payments'] = [$this->paymentPayload(20)];

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payments');

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('pesadas', 0);
        $this->assertDatabaseCount('comprobantes', 0);
        $this->assertDatabaseCount('pagos', 0);
    }

    public function test_empty_legacy_payments_array_still_registers_the_dispatch_as_credit(): void
    {
        $payload = $this->payload();
        $payload['payments'] = [];

        $ticketId = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->json('data.id');

        $this->assertDatabaseHas('comprobantes', [
            'origen_clave' => "VENTA:TICKET:{$ticketId}",
            'saldo_pendiente' => 59.5,
            'estado' => 'PENDIENTE',
        ]);
        $this->assertDatabaseCount('pagos', 0);
    }

    public function test_retail_dispatch_rejects_any_payment_payload(): void
    {
        $payload = $this->payload();
        $payload['payments'] = [$this->paymentPayload(50.755)];

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payments');

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('pagos', 0);
    }

    public function test_retail_total_sums_each_weighing_after_rounding_it_to_cents(): void
    {
        DB::table('precios_historial')
            ->where('id', $this->priceHistoryId)
            ->update(['vigente_hasta' => now()->subSecond()]);
        $this->createGeneralPrice(1.23);
        $payload = $this->payload();
        unset($payload['delivery']);
        $payload['weighings'][0]['tray_count'] = 0;
        $payload['weighings'][0]['read_weight_kg'] = 1.004;
        $payload['weighings'][] = [
            ...$payload['weighings'][0],
            'local_id' => 2,
        ];
        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.weighings.0.amount', 1.23)
            ->assertJsonPath('data.weighings.1.amount', 1.23)
            ->assertJsonPath('data.totals.amount', 2.46);

        $this->assertDatabaseHas('comprobantes', [
            'total' => 2.46,
            'saldo_pendiente' => 2.46,
            'estado' => 'PENDIENTE',
        ]);
        $this->assertDatabaseCount('pagos', 0);
    }

    public function test_return_amounts_are_serialized_with_negative_sign(): void
    {
        $payload = $this->payload();
        $payload['operation_type'] = TicketDespacho::OPERATION_RETURN;
        unset($payload['delivery']);

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->assertJsonPath('data.operation_type', TicketDespacho::OPERATION_RETURN)
            ->assertJsonPath('data.weighings.0.amount', -59.5)
            ->assertJsonPath('data.totals.amount', -59.5);

        $this->assertDatabaseHas('tickets_despacho', [
            'canal' => TicketDespacho::CHANNEL_RETAIL,
            'tipo_operacion' => TicketDespacho::OPERATION_RETURN,
            'vehiculo_entrega_id' => null,
            'conductor_entrega_id' => null,
        ]);
        $this->assertDatabaseCount('movimientos_javas', 0);
    }

    public function test_retail_dispatch_requires_raw_weight_and_rejects_browser_gross_weight(): void
    {
        $payload = $this->payload();
        unset($payload['weighings'][0]['read_weight_kg']);
        $payload['weighings'][0]['gross_weight_kg'] = 999;

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'weighings.0',
                'weighings.0.read_weight_kg',
            ]);

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_both_retail_stations_keep_loose_birds_and_apply_adjustment_per_bird_without_trays(): void
    {
        foreach ([
            1 => [
                'base_url' => '/api/v1/despacho-minorista',
                'weight_source' => 'BALANZA_MINORISTA',
            ],
            2 => [
                'base_url' => '/api/v1/despacho-minorista-2',
                'weight_source' => 'BALANZA_MINORISTA_2',
            ],
        ] as $station => $stationData) {
            $this->getJson("{$stationData['base_url']}/catalogo")->assertOk();
            DB::table('ajustes_peso_minorista')
                ->where('empresa_id', $this->user->empresa_id)
                ->where('estacion', $station)
                ->where('codigo', AjustePesoMinorista::MALE_CLOSED)
                ->update(['gramos_adicionales' => 250]);
            $payload = $this->payload();
            $payload['weighings'][0]['weight_source'] = $stationData['weight_source'];
            $payload['weighings'][0]['tray_count'] = 0;
            unset($payload['delivery']);

            $response = $this->postJson("{$stationData['base_url']}/tickets", $payload)
                ->assertCreated()
                ->assertJsonPath('data.delivery', null)
                ->assertJsonPath('data.totals.trays', 0)
                ->assertJsonPath('data.totals.birds', 5)
                ->assertJsonPath('data.totals.read_weight_kg', 12)
                ->assertJsonPath('data.totals.gross_weight_kg', 13.25)
                ->assertJsonPath('data.totals.tare_weight_kg', 0)
                ->assertJsonPath('data.totals.net_weight_kg', 13.25)
                ->assertJsonPath('data.weighings.0.tray_count', 0)
                ->assertJsonPath('data.weighings.0.birds_per_tray', 5)
                ->assertJsonPath('data.weighings.0.birds', 5)
                ->assertJsonPath('data.weighings.0.adjustment.additional_grams', 250)
                ->assertJsonPath('data.weighings.0.tare_weight_kg', 0)
                ->assertJsonPath('data.weighings.0.gross_weight_kg', 13.25)
                ->assertJsonPath('data.weighings.0.net_weight_kg', 13.25);

            $ticketId = (int) $response->json('data.id');
            $this->assertDatabaseHas('pesadas', [
                'ticket_id' => $ticketId,
                'cantidad_bandejas' => 0,
                'cantidad_aves' => 5,
                'peso_leido_kg' => 12,
                'ajuste_peso_gramos' => 250,
                'peso_bruto_kg' => 13.25,
                'tara_total_kg' => 0,
                'peso_neto_kg' => 13.25,
            ]);
            $this->assertDatabaseHas('tickets_despacho', [
                'id' => $ticketId,
                'cliente_destino_id' => $this->clientId,
                'vehiculo_entrega_id' => null,
                'conductor_entrega_id' => null,
            ]);
            $this->assertDatabaseMissing('movimientos_javas', [
                'ticket_despacho_id' => $ticketId,
            ]);
        }
    }

    public function test_both_retail_stations_apply_zero_adjustment_to_processed_chicken(): void
    {
        $processedTypeId = DB::table('tipos_pollo')->insertGetId([
            'codigo' => TipoPollo::CHICKEN_PROCESSED,
            'nombre' => 'Pollo beneficiado',
            'permite_despacho' => true,
            'estado' => TipoPollo::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $clientPriceListId = (int) DB::table('listas_precios')
            ->where('empresa_id', $this->user->empresa_id)
            ->where('tercero_id', $this->clientId)
            ->value('id');
        DB::table('precios_historial')->insert([
            'lista_precio_id' => $clientPriceListId,
            'tipo_pollo_id' => $processedTypeId,
            'precio_kg' => 10,
            'vigente_desde' => now()->subMinute(),
            'vigente_hasta' => null,
            'registrado_por' => $this->user->id,
            'created_at' => now(),
        ]);
        DB::table('tipos_bandeja')
            ->where('codigo', 'BANDEJA_ESTANDAR')
            ->update(['peso_kg' => 0.5]);

        foreach ([
            1 => [
                'base_url' => '/api/v1/despacho-minorista',
                'weight_source' => 'BALANZA_MINORISTA',
            ],
            2 => [
                'base_url' => '/api/v1/despacho-minorista-2',
                'weight_source' => 'BALANZA_MINORISTA_2',
            ],
        ] as $station => $stationData) {
            $this->getJson("{$stationData['base_url']}/catalogo")->assertOk();
            DB::table('ajustes_peso_minorista')
                ->where('empresa_id', $this->user->empresa_id)
                ->where('estacion', $station)
                ->where('codigo', AjustePesoMinorista::MALE_CLOSED)
                ->update(['gramos_adicionales' => 300]);
            $payload = $this->payload();
            $payload['weighings'][0]['chicken_type_code'] = TipoPollo::CHICKEN_PROCESSED;
            $payload['weighings'][0]['weight_source'] = $stationData['weight_source'];
            $payload['expected_prices'] = [TipoPollo::CHICKEN_PROCESSED => 10];

            $response = $this->postJson("{$stationData['base_url']}/tickets", $payload)
                ->assertCreated()
                ->assertJsonPath('data.totals.trays', 2)
                ->assertJsonPath('data.totals.birds', 10)
                ->assertJsonPath('data.totals.read_weight_kg', 12)
                ->assertJsonPath('data.totals.gross_weight_kg', 12)
                ->assertJsonPath('data.totals.tare_weight_kg', 1)
                ->assertJsonPath('data.totals.net_weight_kg', 11)
                ->assertJsonPath('data.totals.amount', 110)
                ->assertJsonPath('data.weighings.0.chicken_type_code', TipoPollo::CHICKEN_PROCESSED)
                ->assertJsonPath('data.weighings.0.birds', 10)
                ->assertJsonPath('data.weighings.0.adjustment.additional_grams', 0)
                ->assertJsonPath('data.weighings.0.gross_weight_kg', 12)
                ->assertJsonPath('data.weighings.0.tare_weight_kg', 1)
                ->assertJsonPath('data.weighings.0.net_weight_kg', 11);

            $this->assertDatabaseHas('pesadas', [
                'ticket_id' => (int) $response->json('data.id'),
                'tipo_pollo_id' => $processedTypeId,
                'cantidad_bandejas' => 2,
                'cantidad_aves' => 10,
                'peso_leido_kg' => 12,
                'ajuste_peso_gramos' => 0,
                'peso_bruto_kg' => 12,
                'tara_total_kg' => 1,
                'peso_neto_kg' => 11,
            ]);
        }
    }

    public function test_retail_dispatch_rejects_a_non_retail_weight_source(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = 'BALANZA_1';

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.weight_source');

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_each_retail_endpoint_rejects_the_other_stations_scale_source(): void
    {
        $stationOnePayload = $this->payload();
        $stationOnePayload['weighings'][0]['weight_source'] = 'BALANZA_MINORISTA_2';
        $this->postJson('/api/v1/despacho-minorista/tickets', $stationOnePayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.weight_source');

        $stationTwoPayload = $this->payload();
        $stationTwoPayload['weighings'][0]['weight_source'] = 'BALANZA_MINORISTA';
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $stationTwoPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.weight_source');

        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('lecturas_balanza', 0);
    }

    public function test_retail_dispatch_rejects_live_chicken(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['chicken_type_code'] = TipoPollo::CHICKEN_LIVE;

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('weighings.0.chicken_type_code');

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_both_retail_stations_accept_up_to_forty_birds_in_one_selection(): void
    {
        foreach ([
            [
                'endpoint' => '/api/v1/despacho-minorista/tickets',
                'weight_source' => 'BALANZA_MINORISTA',
            ],
            [
                'endpoint' => '/api/v1/despacho-minorista-2/tickets',
                'weight_source' => 'BALANZA_MINORISTA_2',
            ],
        ] as $station) {
            $payload = $this->payload();
            $payload['weighings'][0]['birds_per_tray'] = 40;
            $payload['weighings'][0]['tray_count'] = 0;
            $payload['weighings'][0]['weight_source'] = $station['weight_source'];
            unset($payload['delivery']);

            $response = $this->postJson($station['endpoint'], $payload)
                ->assertCreated()
                ->assertJsonPath('data.totals.birds', 40)
                ->assertJsonPath('data.weighings.0.birds_per_tray', 40)
                ->assertJsonPath('data.weighings.0.tray_count', 0);

            $this->assertDatabaseHas('pesadas', [
                'ticket_id' => (int) $response->json('data.id'),
                'aves_por_bandeja' => 40,
                'cantidad_bandejas' => 0,
                'cantidad_aves' => 40,
            ]);
        }
    }

    public function test_both_retail_stations_reject_more_than_forty_birds_in_one_selection(): void
    {
        foreach ([
            [
                'endpoint' => '/api/v1/despacho-minorista/tickets',
                'weight_source' => 'BALANZA_MINORISTA',
            ],
            [
                'endpoint' => '/api/v1/despacho-minorista-2/tickets',
                'weight_source' => 'BALANZA_MINORISTA_2',
            ],
        ] as $station) {
            $payload = $this->payload();
            $payload['weighings'][0]['birds_per_tray'] = 41;
            $payload['weighings'][0]['weight_source'] = $station['weight_source'];

            $this->postJson($station['endpoint'], $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('weighings.0.birds_per_tray');
        }

        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_retail_validation_errors_are_explained_in_spanish(): void
    {
        $payload = $this->payload();
        unset($payload['operation_type'], $payload['weighings'][0]['weighed_at']);
        $payload['weighings'][0]['birds_per_tray'] = 'muchas';

        $response = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'operation_type',
                'weighings.0.birds_per_tray',
                'weighings.0.weighed_at',
            ]);

        $errors = $response->json('errors');
        $this->assertSame(
            'Selecciona si el registro corresponde a una venta o una devolución.',
            $errors['operation_type'][0]
        );
        $this->assertSame(
            'La cantidad de aves por bandeja debe ser un número entero.',
            $errors['weighings.0.birds_per_tray'][0]
        );
        $this->assertSame(
            'No se recibió la fecha y hora de una pesada.',
            $errors['weighings.0.weighed_at'][0]
        );
        $this->assertStringNotContainsString('validation.', json_encode($errors, JSON_THROW_ON_ERROR));
        $this->assertDatabaseCount('tickets_despacho', 0);
    }

    public function test_retail_retries_reject_changed_data_and_print_only_the_same_station_ticket(): void
    {
        $urls = ['/api/v1/despacho-minorista/tickets', '/api/v1/despacho-minorista-2/tickets'];
        foreach ($urls as $index => $url) {
            $payload = $this->payload();
            $payload['print_requested'] = true;
            $payload['weighings'][0]['weight_source'] = 'MANUAL';
            $saved = $this->postJson($url, $payload)->assertCreated()->json('data');
            $this->assertDatabaseHas('auditoria_eventos', [
                'entidad_id' => $saved['id'], 'accion' => 'SOLICITAR_IMPRESION',
            ]);
            $changed = $payload;
            $changed['weighings'][0]['read_weight_kg'] = 25;
            $this->postJson($url, $changed)->assertUnprocessable()->assertJsonValidationErrors('draft_id');
            $this->postJson($url, $payload)->assertOk()->assertJsonPath('already_registered', true);
            $suffix = '/'.$saved['id'].'/impresion';
            $ref = ['draft_id' => $payload['draft_id']];
            $this->postJson($urls[1 - $index].$suffix, $ref)->assertNotFound();
            $this->postJson($url.$suffix, $ref)->assertOk()->assertJsonPath('data.weighings', $saved['weighings']);
            DB::table('tickets_despacho')->where('id', $saved['id'])->update(['estado' => TicketDespacho::STATUS_VOIDED]);
            $this->postJson($url.$suffix, $ref)->assertUnprocessable()->assertJsonValidationErrors('ticket');
        }
        $this->assertDatabaseCount('tickets_despacho', 2);
        $this->assertDatabaseCount('pesadas', 2);
    }

    public function test_retail_captures_survive_draft_changes_and_new_sales_can_reuse_a_draft(): void
    {
        foreach (['despacho-minorista', 'despacho-minorista-2'] as $station) {
            $url = "/api/v1/{$station}/tickets";
            $payload = $this->payload();
            $payload['weighings'][0]['weight_source'] = 'MANUAL';
            $payload['capture_ids'] = [(string) Str::uuid()];
            $payload['print_requested'] = true;
            $saved = $this->postJson($url, $payload)->assertCreated()
                ->assertJsonPath('capture_ids', $payload['capture_ids'])->json('data');
            $retry = $payload;
            $retry['draft_id'] = (string) Str::uuid();
            $this->postJson($url, $retry)->assertOk()
                ->assertJsonPath('already_registered', true)
                ->assertJsonPath('requested_draft_id', $retry['draft_id'])
                ->assertJsonPath('data.id', $saved['id'])
                ->assertJsonPath('data.draft_id', $saved['draft_id'])
                ->assertJsonPath('message', "El ticket {$saved['code']} ya existe con estas pesadas. No se creó otro ticket.");
            $retry['weighings'][0]['read_weight_kg']++;
            $this->postJson($url, $retry)->assertUnprocessable()->assertJsonValidationErrors('draft_id');

            // Mismo peso, otra captura. Simular también que se perdió la respuesta del segundo registro.
            $payload['capture_ids'] = [(string) Str::uuid()];
            $payload['weighings'][0]['weighed_at'] = now()->subSeconds(10)->toIso8601String();
            $second = $this->postJson($url, $payload)->assertCreated()
                ->assertJsonPath('requested_draft_id', $saved['draft_id'])
                ->assertJsonPath('already_registered', false)->json('data');
            $this->assertNotSame($saved['code'], $second['code']);
            $this->assertNotSame($saved['draft_id'], $second['draft_id']);
            $this->postJson($url, $payload)->assertOk()->assertJsonPath('already_registered', true)
                ->assertJsonPath('data.id', $second['id']);
            $this->postJson($url.'/'.$second['id'].'/impresion', ['draft_id' => $second['draft_id']])
                ->assertOk()->assertJsonPath('data.code', $second['code']);
        }
        $this->assertDatabaseCount('tickets_despacho', 4);
        $this->assertDatabaseCount('pesadas', 4);
        $this->assertDatabaseCount('capturas_minoristas', 4);
        $this->assertDatabaseCount('movimientos_javas', 4);
        $this->assertDatabaseCount('comprobantes', 4);
    }

    public function test_retail_does_not_register_a_partial_duplicate_or_repeated_capture(): void
    {
        $url = '/api/v1/despacho-minorista/tickets';
        $payload = $this->payload();
        $payload['capture_ids'] = [(string) Str::uuid()];
        $this->postJson($url, $payload)->assertCreated();
        $payload['draft_id'] = (string) Str::uuid();
        $payload['weighings'][] = [...$payload['weighings'][0], 'local_id' => 2];
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('capture_ids');
        $payload['capture_ids'][] = $payload['capture_ids'][0];
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('capture_ids.1');
        $payload['capture_ids'][1] = (string) Str::uuid();
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('capture_ids');
        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('capturas_minoristas', 1);
        $this->assertDatabaseCount('lecturas_balanza', 1);
    }

    public function test_retail_can_recover_a_list_saved_before_capture_ids_were_sent(): void
    {
        $this->createGeneralPrice(9);
        $url = '/api/v1/despacho-minorista-2/tickets';
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = 'BALANZA_MINORISTA_2';
        $payload['client_id'] = null;
        $payload['delivery'] = null;
        $payload['expected_prices'] = ['POLLO_PELADO' => 9];
        $original = $this->postJson($url, $payload)->assertCreated()->json('data');
        $payload['capture_ids'] = [(string) Str::uuid()];
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('already_registered', true)
            ->assertJsonPath('data.code', $original['code']);
        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('capturas_minoristas', 1);
    }

    public function test_legacy_draft_requires_new_captures_after_closure_to_issue_another_ticket(): void
    {
        $url = '/api/v1/despacho-minorista/tickets';
        $payload = $this->payload();
        $saved = $this->postJson($url, $payload)->assertCreated()->json('data');
        $payload['capture_ids'] = [(string) Str::uuid()];
        $payload['weighings'][0]['read_weight_kg'] = 13;
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('draft_id');
        $this->travel(10)->seconds();
        $payload['weighings'][0]['weighed_at'] = now()->toIso8601String();
        $next = $this->postJson($url, $payload)->assertCreated()->json('data');
        $this->assertNotSame($saved['id'], $next['id']);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.id', $next['id']);
        $this->assertDatabaseCount('tickets_despacho', 2);
    }

    public function test_retail_stations_reject_an_unexpected_net_weight_before_saving(): void
    {
        foreach (['despacho-minorista', 'despacho-minorista-2'] as $station) {
            $payload = $this->payload();
            $payload['weighings'][0]['weight_source'] = 'MANUAL';
            $payload['weighings'][0]['expected_net_kg'] = 500;
            $this->postJson("/api/v1/{$station}/tickets", $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('weighings.0.expected_net_kg');
        }
        $this->assertDatabaseCount('tickets_despacho', 0);
        $this->assertDatabaseCount('pesadas', 0);
    }

    public function test_retail_stations_share_a_sequence_across_moved_tickets(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = 'MANUAL';
        $saved = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)->assertCreated()->json('data');
        DB::table('jornadas_operativas')->update(['fecha_operativa' => '2020-01-01']);
        $payload['draft_id'] = (string) Str::uuid();
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)->assertCreated()
            ->assertJsonPath('data.code', substr($saved['code'], 0, -3).'002');
    }

    public function test_repeating_the_same_retail_draft_is_idempotent(): void
    {
        $payload = $this->payload();

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)->assertCreated();
        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertOk()
            ->assertJsonPath('already_registered', true)
            ->assertJsonPath('data.channel', TicketDespacho::CHANNEL_RETAIL);

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 1);
        $this->assertDatabaseCount('lecturas_balanza', 1);
    }

    public function test_retail_idempotency_rejects_a_uuid_from_another_branch(): void
    {
        $payload = $this->payload();

        $ticketId = $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertCreated()
            ->json('data.id');
        $otherBranchId = DB::table('sucursales')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'MINORISTA-SECUNDARIA',
            'nombre' => 'Sucursal minorista secundaria',
            'zona_horaria' => 'America/Lima',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $journeyId = DB::table('tickets_despacho')->where('id', $ticketId)->value('jornada_id');
        DB::table('jornadas_operativas')
            ->where('id', $journeyId)
            ->update(['sucursal_id' => $otherBranchId]);

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('draft_id');

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 1);
        $this->assertDatabaseCount('lecturas_balanza', 1);
    }

    public function test_retail_idempotency_rejects_a_draft_registered_by_the_other_station(): void
    {
        $stationOnePayload = $this->payload();
        $this->postJson('/api/v1/despacho-minorista/tickets', $stationOnePayload)
            ->assertCreated();

        $stationTwoPayload = $stationOnePayload;
        $stationTwoPayload['weighings'][0]['weight_source'] = 'BALANZA_MINORISTA_2';
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $stationTwoPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('draft_id');

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 1);
        $this->assertDatabaseCount('lecturas_balanza', 1);
        $this->assertDatabaseMissing('balanzas', [
            'sucursal_id' => $this->branchId,
            'codigo' => 'BALANZA_MINORISTA_2',
        ]);
    }

    public function test_manual_retail_idempotency_is_also_scoped_to_its_station(): void
    {
        $payload = $this->payload();
        $payload['weighings'][0]['weight_source'] = 'MANUAL';

        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertCreated();
        $this->postJson('/api/v1/despacho-minorista-2/tickets', $payload)
            ->assertOk()
            ->assertJsonPath('already_registered', true);
        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('draft_id');

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 1);
        $this->assertDatabaseCount('lecturas_balanza', 0);
    }

    public function test_retail_idempotency_rejects_a_uuid_already_used_by_wholesale(): void
    {
        $payload = $this->payload();
        $journeyId = DB::table('jornadas_operativas')->insertGetId([
            'sucursal_id' => $this->branchId,
            'fecha_operativa' => today('America/Lima')->toDateString(),
            'estado' => 'ABIERTA',
            'abierta_por' => $this->user->id,
            'inicio_at' => now()->subHour(),
            'cierre_programado_at' => now()->addHours(10),
        ]);
        DB::table('tickets_despacho')->insert([
            'jornada_id' => $journeyId,
            'codigo' => 'D-OTRO-CANAL',
            'referencia_externa' => $payload['draft_id'],
            'canal' => TicketDespacho::CHANNEL_WHOLESALE,
            'tipo_operacion' => TicketDespacho::OPERATION_DISPATCH,
            'cliente_destino_id' => $this->clientId,
            'estado' => TicketDespacho::STATUS_CLOSED,
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/v1/despacho-minorista/tickets', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('draft_id');

        $this->assertDatabaseCount('tickets_despacho', 1);
        $this->assertDatabaseCount('pesadas', 0);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'draft_id' => (string) Str::uuid(),
            'client_id' => $this->clientId,
            'operation_type' => TicketDespacho::OPERATION_DISPATCH,
            'expected_prices' => [
                TipoPollo::CHICKEN_DRESSED => 8.5,
            ],
            'delivery' => [
                'mode' => TicketDespacho::DELIVERY_MODE_COMPANY_TRUCK,
                'vehicle_id' => $this->deliveryVehicleId,
                'driver_id' => $this->deliveryDriverId,
            ],
            'weighings' => [[
                'local_id' => 1,
                'chicken_type_code' => TipoPollo::CHICKEN_DRESSED,
                'adjustment_code' => AjustePesoMinorista::MALE_CLOSED,
                'tray_type_code' => 'BANDEJA_ESTANDAR',
                'weight_source' => 'BALANZA_MINORISTA',
                'birds_per_tray' => 5,
                'tray_count' => 2,
                'read_weight_kg' => 12,
                'weighed_at' => now('America/Lima')->subMinute()->toIso8601String(),
            ]],
        ];
    }

    /**
     * @param  array{method_id: ?int, account_id: ?int}  $paymentDefaults
     * @return array<string, mixed>
     */
    private function configurationPayload(array $paymentDefaults): array
    {
        return [
            'default_adjustment_code' => AjustePesoMinorista::MALE_CLOSED,
            'adjustments' => [[
                'code' => AjustePesoMinorista::MALE_CLOSED,
                'additional_grams' => 0,
            ]],
            'payment_defaults' => $paymentDefaults,
        ];
    }

    private function createGeneralPrice(float $price): int
    {
        $listId = DB::table('listas_precios')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tercero_id' => null,
            'codigo' => 'GENERAL-MINORISTA',
            'nombre' => 'Precios generales minoristas',
            'operacion' => 'VENTA',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('precios_historial')->insertGetId([
            'lista_precio_id' => $listId,
            'tipo_pollo_id' => $this->typeId,
            'precio_kg' => $price,
            'vigente_desde' => now()->subMinute(),
            'vigente_hasta' => null,
            'registrado_por' => $this->user->id,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function paymentPayload(float|string $amount): array
    {
        return [
            'idempotency_key' => (string) Str::uuid(),
            'metodo_pago_id' => $this->cashMethodId,
            'cuenta_destino_id' => $this->cashAccountId,
            'moneda' => 'PEN',
            'importe' => $amount,
        ];
    }

    private function resetResolvedWebSession(): void
    {
        $this->app['auth']->guard('web')->forgetUser();
        $this->app['auth']->forgetGuards();
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
    }
}
