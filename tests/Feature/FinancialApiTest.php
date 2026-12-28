<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\TipoPollo;
use App\Models\User;
use App\Services\FinancialCounterpartySummaryService;
use App\Services\FinancialMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FinancialApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $role = Role::query()->create([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'FINANZAS_TEST',
            'nombre' => 'Finanzas test',
        ]);
        $role->permissions()->attach(
            Permission::query()->where('codigo', 'MODULO_FINANZAS')->value('id')
        );
        $this->user->roles()->attach($role);
        Sanctum::actingAs($this->user, ['api']);
    }

    public function test_financial_routes_never_use_public_directory_bypass(): void
    {
        config()->set('directory.public_access', true);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/finanzas/entidades')->assertUnauthorized();
    }

    public function test_entities_and_accounts_are_scoped_and_deactivated_instead_of_deleted(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR NORTE', '20111111111');

        $entityId = $this->postJson('/api/v1/finanzas/entidades', [
            'tipo' => 'EXTERNA',
            'proveedor_id' => $provider,
            'tipo_documento' => 'RUC',
            'numero_documento' => '20555555555',
            'razon_social' => 'Banco del proveedor',
        ])->assertCreated()
            ->assertJsonPath('data.tipo', 'EXTERNA')
            ->json('data.id');

        $accountId = $this->postJson("/api/v1/finanzas/entidades/{$entityId}/cuentas", [
            'tipo' => 'BANCO',
            'alias' => 'Cuenta principal proveedor',
            'banco' => 'Banco Uno',
            'numero_cuenta' => '001-999',
            'moneda' => 'PEN',
        ])->assertCreated()
            ->assertJsonPath('data.estado', 'ACTIVO')
            ->json('data.id');

        $this->deleteJson("/api/v1/finanzas/entidades/{$entityId}")
            ->assertUnprocessable();
        $this->deleteJson("/api/v1/finanzas/cuentas/{$accountId}")->assertOk();
        $this->deleteJson("/api/v1/finanzas/entidades/{$entityId}")->assertOk();

        $this->assertDatabaseHas('cuentas_financieras', ['id' => $accountId, 'estado' => 'INACTIVO']);
        $this->assertDatabaseHas('entidades_financieras', ['id' => $entityId, 'estado' => 'INACTIVO']);
        $this->assertDatabaseHas('auditoria_eventos', [
            'empresa_id' => $this->user->empresa_id,
            'entidad' => 'cuentas_financieras',
            'entidad_id' => (string) $accountId,
            'accion' => 'DESACTIVAR',
        ]);
    }

    public function test_financial_entities_from_another_company_are_not_visible_or_mutable(): void
    {
        $otherUser = User::factory()->create();
        $foreignEntity = DB::table('entidades_financieras')->insertGetId([
            'empresa_id' => $otherUser->empresa_id,
            'tipo' => 'PROPIA',
            'razon_social' => 'ENTIDAD DE OTRA EMPRESA',
            'estado' => 'ACTIVO',
            'created_by' => $otherUser->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/finanzas/entidades')
            ->assertOk()
            ->assertJsonMissing(['razon_social' => 'ENTIDAD DE OTRA EMPRESA']);
        $this->deleteJson("/api/v1/finanzas/entidades/{$foreignEntity}")->assertNotFound();
    }

    public function test_customer_collection_updates_receivable_balance_and_is_idempotent(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE UNO', '10111111');
        [$entity, $account] = $this->ownAccount();
        $document = $this->document('VENTA', $client, '100.00', 'CXC-1');
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');
        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key,
            'tipo' => 'COBRO_CLIENTE',
            'cliente_id' => $client,
            'cuenta_destino_id' => $account,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '40.00',
            'aplicaciones' => [[
                'lado' => 'CXC',
                'comprobante_id' => $document,
                'importe_aplicado' => '40.00',
            ]],
        ];

        $this->postJson('/api/v1/finanzas/movimientos', $payload)
            ->assertCreated()
            ->assertJsonPath('data.importe', '40.00')
            ->assertJsonPath('meta.idempotent', false);
        $this->postJson('/api/v1/finanzas/movimientos', $payload)
            ->assertOk()
            ->assertJsonPath('meta.idempotent', true);

        $this->assertDatabaseCount('pagos', 1);
        $this->assertDatabaseHas('comprobantes', [
            'id' => $document,
            'saldo_pendiente' => '60',
            'estado' => 'PARCIAL',
        ]);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.entidad.id', $entity)
            ->assertJsonPath('data.0.saldo', '40.00')
            ->assertJsonPath('cartera.por_cobrar', '60.00');
    }

    public function test_customer_accounts_limit_the_portfolio_and_validate_mixed_ticket_payments_and_reversals(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE CUENTAS', '10111222');
        [, $account] = $this->ownAccount();
        $regular = $this->document('VENTA', $client, '25.00', 'VENTA-GENERAL');
        $mixed = $this->document('VENTA', $client, '100.00', 'VENTA-MIXTA');
        $turkey = $this->document('VENTA', $client, '45.00', 'VENTA-PAVO');
        $this->turkeyLine($mixed, '60.00');
        $this->turkeyLine($turkey, '45.00');
        $url = "/api/v1/finanzas/cartera?lado=CXC&cliente_id={$client}";
        $this->getJson($url.'&cuenta_cliente=PAVO&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $mixed)
            ->assertJsonPath('data.0.total', '60.00')
            ->assertJsonPath('data.0.saldo_pendiente', '60.00')
            ->assertJsonPath('resumen.cargos_pendientes', '105.00');
        $this->getJson($url.'&cuenta_cliente=GENERAL')->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.1.total', '40.00')
            ->assertJsonPath('resumen.saldo_neto', '65.00');
        $this->getJson($url)->assertOk()->assertJsonPath('resumen.saldo_neto', '170.00');
        $this->getJson($url.'&cuenta_cliente=OTRA')->assertUnprocessable()->assertJsonValidationErrors('cuenta_cliente');
        $this->getJson('/api/v1/finanzas/cartera?lado=CXP&cuenta_cliente=PAVO')->assertUnprocessable()
            ->assertJsonValidationErrors('cuenta_cliente');

        $payments = '/api/v1/finanzas/movimientos';
        $payload = [
            'idempotency_key' => (string) Str::uuid(), 'tipo' => 'COBRO_CLIENTE', 'cliente_id' => $client,
            'cuenta_destino_id' => $account, 'cuenta_cliente' => 'PAVO', 'moneda' => 'PEN', 'importe' => '65.00',
            'metodo_pago_id' => DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id'),
        ];
        $apply = static fn (int $id, string $amount): array => [[
            'lado' => 'CXC', 'comprobante_id' => $id, 'importe_aplicado' => $amount,
        ]];
        foreach ([['PAVO', $regular, '1.00'], ['GENERAL', $turkey, '1.00'], ['PAVO', $mixed, '60.01'], ['GENERAL', $mixed, '40.01']] as [$side, $id, $amount]) {
            $this->postJson($payments, [
                ...$payload, 'cuenta_cliente' => $side, 'aplicaciones' => $apply($id, $amount),
            ])->assertUnprocessable()->assertJsonValidationErrors('aplicaciones.0.importe_aplicado');
        }
        $this->postJson($payments, [...$payload, 'cuenta_cliente' => 'OTRA'])->assertUnprocessable()
            ->assertJsonValidationErrors('cuenta_cliente');
        $this->assertDatabaseCount('pagos', 0);

        $payment = [...$payload, 'aplicaciones' => $apply($mixed, '60.00')];
        $id = $this->postJson($payments, $payment)->assertCreated()->assertJsonPath('data.cuenta_cliente', 'PAVO')->json('data.id');
        $this->postJson($payments, $payment)->assertOk()->assertJsonPath('meta.idempotent', true);
        $this->postJson($payments, [...$payment, 'cuenta_cliente' => 'GENERAL'])->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');
        $this->getJson($url.'&cuenta_cliente=PAVO')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $turkey);
        $this->getJson($url.'&cuenta_cliente=PAVO&solo_pendientes=0&estado=PAGADO')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $mixed)
            ->assertJsonPath('data.0.saldo_pendiente', '0.00');
        $this->getJson($url.'&cuenta_cliente=GENERAL')->assertOk()
            ->assertJsonPath('data.1.estado', 'PENDIENTE')
            ->assertJsonPath('data.1.saldo_pendiente', '40.00');
        $this->postJson($payments, [
            ...$payload, 'idempotency_key' => (string) Str::uuid(), 'aplicaciones' => $apply($mixed, '1.00'),
        ])->assertUnprocessable()->assertJsonValidationErrors('aplicaciones.0.importe_aplicado');
        unset($payload['cuenta_cliente']);
        $this->postJson($payments, [
            ...$payload, 'idempotency_key' => (string) Str::uuid(), 'importe' => '15.00', 'aplicaciones' => $apply($mixed, '15.00'),
        ])->assertCreated()->assertJsonPath('data.cuenta_cliente', 'GENERAL');
        $this->postJson("{$payments}/{$id}/anular", ['motivo' => 'Anular solo el abono de pavo'])->assertOk()
            ->assertJsonPath('reversa.cuenta_cliente', 'PAVO');
        $this->assertDatabaseHas('comprobantes', ['id' => $mixed, 'saldo_pendiente' => 85]);
        $this->getJson($url.'&cuenta_cliente=PAVO')->assertOk()->assertJsonPath('data.0.saldo_pendiente', '60.00');
        $this->getJson($url.'&cuenta_cliente=GENERAL')->assertOk()->assertJsonPath('data.1.saldo_pendiente', '25.00');
    }

    public function test_a_turkey_payment_can_cover_a_payable_without_touching_regular_customer_debt(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE DIRECTO PAVO', '10222333');
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR DIRECTO PAVO', '20222222333');
        [, $external] = $this->externalAccount($provider);
        $mixed = $this->document('VENTA', $client, '100.00', 'MIXTO-DIRECTO');
        $this->turkeyLine($mixed, '30.00');
        $payable = $this->document('COMPRA', $provider, '80.00', 'CXP-DIRECTO');
        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(), 'tipo' => 'PAGO_DIRECTO', 'cliente_id' => $client,
            'cuenta_cliente' => 'PAVO', 'proveedor_id' => $provider, 'cuenta_destino_id' => $external,
            'metodo_pago_id' => DB::table('metodos_pago')->where('codigo', 'DEPOSITO')->value('id'),
            'moneda' => 'PEN', 'importe' => '50.00', 'referencia' => 'OP-PAVO',
            'aplicaciones' => [
                ['lado' => 'CXC', 'comprobante_id' => $mixed, 'importe_aplicado' => '30.00'],
                ['lado' => 'CXP', 'comprobante_id' => $payable, 'importe_aplicado' => '50.00'],
            ],
        ])->assertCreated()->assertJsonPath('data.cuenta_cliente', 'PAVO');
        $this->assertDatabaseHas('comprobantes', ['id' => $payable, 'saldo_pendiente' => 30]);
        $this->getJson("/api/v1/finanzas/cartera?lado=CXC&cliente_id={$client}&cuenta_cliente=GENERAL")
            ->assertOk()->assertJsonPath('resumen.saldo_neto', '70.00');
    }

    public function test_retail_advances_and_refunds_keep_the_selected_customer_account(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE MINORISTA PAVO', '10222344');
        [, $account] = $this->ownAccount();
        $credit = $this->document('VENTA', $client, '30.00', 'ABONO-MIXTO', 'ABONO');
        $this->turkeyLine($credit, '10.00');
        $payments = '/api/v1/finanzas/movimientos';
        $base = [
            'cliente_id' => $client, 'cuenta_cliente' => 'PAVO', 'moneda' => 'PEN',
            'metodo_pago_id' => DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id'),
        ];
        $this->postJson($payments, [
            ...$base, 'idempotency_key' => (string) Str::uuid(), 'tipo' => 'COBRO_MINORISTA',
            'cuenta_destino_id' => $account, 'importe' => '30.00',
        ])->assertCreated()->assertJsonPath('data.cuenta_cliente', 'PAVO')->assertJsonCount(0, 'data.aplicaciones');
        $refund = static fn (string $amount): array => [
            ...$base, 'idempotency_key' => (string) Str::uuid(), 'tipo' => 'REEMBOLSO_CLIENTE',
            'cuenta_origen_id' => $account, 'importe' => $amount,
            'aplicaciones' => [['lado' => 'CXC', 'comprobante_id' => $credit, 'importe_aplicado' => $amount]],
        ];
        $this->postJson($payments, $refund('10.01'))->assertUnprocessable()
            ->assertJsonValidationErrors('aplicaciones.0.importe_aplicado');
        $this->postJson($payments, $refund('10.00'))->assertCreated()->assertJsonPath('data.cuenta_cliente', 'PAVO');
        $url = "/api/v1/finanzas/cartera?lado=CXC&naturaleza=ABONO&cliente_id={$client}";
        $this->getJson($url.'&cuenta_cliente=PAVO')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'&cuenta_cliente=GENERAL')->assertOk()->assertJsonPath('resumen.abonos_pendientes', '20.00');
    }

    public function test_movement_list_filters_by_type_and_inclusive_date_range_and_orders_newest_first(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE LISTADO DIARIO', '10111112');
        [, $account] = $this->ownAccount();
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');
        $targetDate = today()->toDateString();
        $otherDate = today()->subDay()->toDateString();

        $register = function (string $type, string $dateTime) use ($client, $account, $method): int {
            return (int) $this->postJson('/api/v1/finanzas/movimientos', [
                'idempotency_key' => (string) Str::uuid(),
                'tipo' => $type,
                'fecha_hora' => $dateTime,
                'cliente_id' => $type === 'COBRO_CLIENTE' ? $client : null,
                'cuenta_destino_id' => $account,
                'metodo_pago_id' => $method,
                'moneda' => 'PEN',
                'importe' => '10.00',
                'aplicaciones' => [],
            ])->assertCreated()->json('data.id');
        };

        $earlierId = $register('COBRO_CLIENTE', "{$targetDate} 09:15:00");
        $laterId = $register('COBRO_CLIENTE', "{$targetDate} 18:45:00");
        $register('COBRO_MINORISTA', "{$targetDate} 20:00:00");
        $previousDayId = $register('COBRO_CLIENTE', "{$otherDate} 23:55:00");

        $response = $this->getJson(
            "/api/v1/finanzas/movimientos?tipo=COBRO_CLIENTE&desde={$targetDate}&hasta={$targetDate}&per_page=100",
        )->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.fecha_hora', "{$targetDate} 18:45:00")
            ->assertJsonPath('data.1.fecha_hora', "{$targetDate} 09:15:00");

        $this->assertSame(
            [$laterId, $earlierId],
            collect($response->json('data'))->pluck('id')->all(),
        );
        $this->assertSame(
            ['COBRO_CLIENTE'],
            collect($response->json('data'))->pluck('tipo')->unique()->values()->all(),
        );

        $rangeResponse = $this->getJson(
            "/api/v1/finanzas/movimientos?tipo=COBRO_CLIENTE&desde={$otherDate}&hasta={$targetDate}&per_page=100",
        )->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->assertSame(
            [$laterId, $earlierId, $previousDayId],
            collect($rangeResponse->json('data'))->pluck('id')->all(),
        );

        $this->getJson(
            "/api/v1/finanzas/movimientos?desde={$targetDate}&hasta={$otherDate}",
        )->assertUnprocessable()
            ->assertJsonValidationErrors('hasta');
    }

    public function test_movement_history_and_trace_filter_by_public_sale_station_without_assigning_old_payments(): void
    {
        $client = $this->thirdParty('CLIENTE', 'VENTA PUBLICO', '10555554');
        foreach ([null, 1, 2] as $station) {
            DB::table('pagos')->insert([
                'empresa_id' => $this->user->empresa_id, 'codigo' => 'PG-'.($station ?? 'HISTORICO'),
                'tipo' => $station === 2 ? 'COBRO_MINORISTA' : 'COBRO_CLIENTE',
                'cliente_id' => $station === 2 ? null : $client,
                'estacion_minorista' => $station, 'fecha_hora' => now(), 'direccion' => 'INGRESO',
                'estado' => 'REGISTRADO', 'moneda' => 'PEN', 'importe' => '10.00', 'metodo' => 'EFECTIVO',
                'created_by' => $this->user->id, 'created_at' => now(),
            ]);
        }

        foreach (['movimientos', 'trazabilidad'] as $endpoint) {
            $path = '/api/v1/finanzas/'.$endpoint;
            $this->getJson($path)->assertOk()->assertJsonCount(3, 'data')
                ->assertJsonFragment(['codigo' => 'PG-HISTORICO', 'estacion_minorista' => null]);
            foreach ([1, 2] as $station) {
                $this->getJson($path.'?estacion_minorista='.$station)->assertOk()->assertJsonPath('meta.total', 1)
                    ->assertJsonPath('data.0.codigo', 'PG-'.$station)->assertJsonPath('data.0.estacion_minorista', $station);
            }
            $this->getJson($path.'?estacion_minorista=3')->assertUnprocessable()
                ->assertJsonValidationErrors('estacion_minorista');
        }
    }

    public function test_each_movement_flow_rejects_fields_that_do_not_belong_to_it(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE FLUJOS', '10555555');
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR FLUJOS', '20555555555');
        [, $ownDestination] = $this->ownAccount();
        [, $ownOrigin] = $this->ownAccount();
        [, $externalDestination] = $this->externalAccount($provider);
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');

        $cases = [
            'customer collection with an origin account' => [
                'field' => 'cuenta_origen_id',
                'payload' => [
                    'tipo' => 'COBRO_CLIENTE',
                    'cliente_id' => $client,
                    'cuenta_origen_id' => $ownOrigin,
                    'cuenta_destino_id' => $ownDestination,
                    'metodo_pago_id' => $method,
                ],
            ],
            'provider payment with a customer' => [
                'field' => 'cliente_id',
                'payload' => [
                    'tipo' => 'PAGO_PROVEEDOR',
                    'cliente_id' => $client,
                    'proveedor_id' => $provider,
                    'cuenta_origen_id' => $ownOrigin,
                    'cuenta_destino_id' => $externalDestination,
                    'metodo_pago_id' => $method,
                ],
            ],
            'provider payment without an external destination' => [
                'field' => 'cuenta_destino_id',
                'payload' => [
                    'tipo' => 'PAGO_PROVEEDOR',
                    'proveedor_id' => $provider,
                    'cuenta_origen_id' => $ownOrigin,
                    'metodo_pago_id' => $method,
                ],
            ],
            'direct payment with an own origin account' => [
                'field' => 'cuenta_origen_id',
                'payload' => [
                    'tipo' => 'PAGO_DIRECTO',
                    'cliente_id' => $client,
                    'proveedor_id' => $provider,
                    'cuenta_origen_id' => $ownOrigin,
                    'cuenta_destino_id' => $externalDestination,
                    'metodo_pago_id' => $method,
                ],
            ],
            'retail collection with a provider' => [
                'field' => 'proveedor_id',
                'payload' => [
                    'tipo' => 'COBRO_MINORISTA',
                    'cliente_id' => $client,
                    'proveedor_id' => $provider,
                    'cuenta_destino_id' => $ownDestination,
                    'metodo_pago_id' => $method,
                ],
            ],
            'customer refund with a destination account' => [
                'field' => 'cuenta_destino_id',
                'payload' => [
                    'tipo' => 'REEMBOLSO_CLIENTE',
                    'cliente_id' => $client,
                    'cuenta_origen_id' => $ownOrigin,
                    'cuenta_destino_id' => $ownDestination,
                    'metodo_pago_id' => $method,
                ],
            ],
            'opening balance with a customer' => [
                'field' => 'cliente_id',
                'payload' => [
                    'tipo' => 'SALDO_INICIAL',
                    'cliente_id' => $client,
                    'cuenta_destino_id' => $ownDestination,
                ],
            ],
            'adjustment with a provider' => [
                'field' => 'proveedor_id',
                'payload' => [
                    'tipo' => 'AJUSTE',
                    'proveedor_id' => $provider,
                    'cuenta_destino_id' => $ownDestination,
                ],
            ],
            'internal transfer with a customer' => [
                'field' => 'cliente_id',
                'payload' => [
                    'tipo' => 'TRANSFERENCIA_INTERNA',
                    'cliente_id' => $client,
                    'cuenta_origen_id' => $ownOrigin,
                    'cuenta_destino_id' => $ownDestination,
                ],
            ],
        ];

        foreach ($cases as $case) {
            $this->postJson('/api/v1/finanzas/movimientos', [
                'idempotency_key' => (string) Str::uuid(),
                'moneda' => 'PEN',
                'importe' => '10.00',
                'aplicaciones' => [],
                ...$case['payload'],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors($case['field']);
        }

        $this->assertDatabaseCount('pagos', 0);
    }

    public function test_a_foreign_or_inactive_actor_cannot_void_a_company_movement(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE ACTOR', '10666666');
        [, $account] = $this->ownAccount();
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');
        $paymentId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'COBRO_CLIENTE',
            'cliente_id' => $client,
            'cuenta_destino_id' => $account,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '15.00',
            'aplicaciones' => [],
        ])->assertCreated()->json('data.id');
        $foreignActor = User::factory()->create();

        try {
            app(FinancialMovementService::class)->void(
                (int) $this->user->empresa_id,
                $foreignActor,
                (int) $paymentId,
                'Intento de otra empresa',
            );
            $this->fail('La anulacion debio rechazar al actor de otra empresa.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->user->update(['estado' => 'INACTIVO']);
        try {
            app(FinancialMovementService::class)->void(
                (int) $this->user->empresa_id,
                $this->user,
                (int) $paymentId,
                'Intento de un usuario inactivo',
            );
            $this->fail('La anulacion debio rechazar al actor inactivo.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('pagos', [
            'id' => $paymentId,
            'estado' => 'REGISTRADO',
            'reversa_de_pago_id' => null,
        ]);
        $this->assertDatabaseCount('pagos', 1);
    }

    public function test_an_outflow_can_be_registered_before_the_opening_balance_is_loaded(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR SIN SALDO', '20666666666');
        [, $account] = $this->ownAccount();
        [, $providerAccount] = $this->externalAccount($provider);
        $payable = $this->document('COMPRA', $provider, '80.00', 'CXP-SIN-SALDO');
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_PROVEEDOR',
            'proveedor_id' => $provider,
            'cuenta_origen_id' => $account,
            'cuenta_destino_id' => $providerAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '10.00',
            'aplicaciones' => [[
                'lado' => 'CXP',
                'comprobante_id' => $payable,
                'importe_aplicado' => '10.00',
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.importe', '10.00');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $payable,
            'saldo_pendiente' => 70,
            'estado' => 'PARCIAL',
        ]);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '-10.00');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_INICIAL',
            'cuenta_destino_id' => $account,
            'moneda' => 'PEN',
            'importe' => '50.00',
            'aplicaciones' => [],
        ])->assertCreated();

        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '40.00');
    }

    public function test_an_unapplied_provider_payment_can_be_applied_later_without_moving_cash_again(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR CON ANTICIPO', '20611111111');
        [, $ownAccount] = $this->ownAccount();
        [, $providerAccount] = $this->externalAccount($provider);
        $firstPayable = $this->document('COMPRA', $provider, '5600.00', 'CXP-ANTICIPO-1');
        $secondPayable = $this->document('COMPRA', $provider, '300.00', 'CXP-ANTICIPO-2');
        $method = DB::table('metodos_pago')->where('codigo', 'DEPOSITO')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_INICIAL',
            'cuenta_destino_id' => $ownAccount,
            'moneda' => 'PEN',
            'importe' => '960.00',
            'aplicaciones' => [],
        ])->assertCreated();

        $originalKey = (string) Str::uuid();
        $paymentPayload = [
            'idempotency_key' => $originalKey,
            'tipo' => 'PAGO_PROVEEDOR',
            'proveedor_id' => $provider,
            'cuenta_origen_id' => $ownAccount,
            'cuenta_destino_id' => $providerAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '960.00',
            'referencia' => 'ANT-960',
            'aplicaciones' => [],
        ];
        $paymentId = $this->postJson('/api/v1/finanzas/movimientos', $paymentPayload)
            ->assertCreated()
            ->assertJsonPath('data.aplicacion.estado', 'SIN_APLICAR')
            ->assertJsonPath('data.aplicacion.importe_sin_aplicar', '960.00')
            ->json('data.id');

        $summaryBefore = app(FinancialCounterpartySummaryService::class)
            ->forProvider((int) $this->user->empresa_id, $provider);
        $this->assertSame('4940.00', $summaryBefore['pending']);
        $this->getJson('/api/v1/finanzas/movimientos?aplicacion_estado=CON_SALDO')
            ->assertOk()
            ->assertJsonPath('data.0.id', $paymentId);

        $firstApplicationKey = (string) Str::uuid();
        $firstApplicationPayload = [
            'idempotency_key' => $firstApplicationKey,
            'aplicaciones' => [
                ['comprobante_id' => $firstPayable, 'importe_aplicado' => '600.00'],
                ['comprobante_id' => $secondPayable, 'importe_aplicado' => '300.00'],
            ],
            'observaciones' => 'Distribución inicial del anticipo',
        ];
        $this->postJson(
            "/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones",
            $firstApplicationPayload,
        )
            ->assertCreated()
            ->assertJsonPath('meta.idempotent', false)
            ->assertJsonPath('data.aplicacion.estado', 'PARCIAL')
            ->assertJsonPath('data.aplicacion.importe_aplicado', '900.00')
            ->assertJsonPath('data.aplicacion.importe_sin_aplicar', '60.00');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $firstPayable,
            'saldo_pendiente' => 5000,
            'estado' => 'PARCIAL',
        ]);
        $this->assertDatabaseHas('comprobantes', [
            'id' => $secondPayable,
            'saldo_pendiente' => 0,
            'estado' => 'PAGADO',
        ]);
        $this->assertDatabaseHas('pago_aplicaciones', [
            'pago_id' => $paymentId,
            'comprobante_id' => $firstPayable,
            'importe_aplicado' => 600,
        ]);
        $this->assertDatabaseCount('pagos', 2);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '0.00');

        $this->postJson(
            "/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones",
            $firstApplicationPayload,
        )
            ->assertOk()
            ->assertJsonPath('meta.idempotent', true)
            ->assertJsonPath('data.aplicacion.importe_aplicado', '900.00');

        $this->postJson(
            "/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones",
            [
                ...$firstApplicationPayload,
                'aplicaciones' => [[
                    'comprobante_id' => $firstPayable,
                    'importe_aplicado' => '10.00',
                ]],
            ],
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->postJson(
            "/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones",
            [
                'idempotency_key' => (string) Str::uuid(),
                'aplicaciones' => [[
                    'comprobante_id' => $firstPayable,
                    'importe_aplicado' => '60.00',
                ]],
            ],
        )
            ->assertCreated()
            ->assertJsonPath('data.aplicacion.estado', 'APLICADO')
            ->assertJsonPath('data.aplicacion.importe_sin_aplicar', '0.00');

        $this->assertDatabaseHas('pago_aplicaciones', [
            'pago_id' => $paymentId,
            'comprobante_id' => $firstPayable,
            'importe_aplicado' => 660,
        ]);
        $this->assertDatabaseCount('pago_aplicacion_operaciones', 2);
        $this->assertDatabaseHas('auditoria_eventos', [
            'empresa_id' => $this->user->empresa_id,
            'entidad' => 'pagos',
            'entidad_id' => (string) $paymentId,
            'accion' => 'APLICAR_ANTICIPO',
        ]);
        $this->getJson('/api/v1/finanzas/movimientos?aplicacion_estado=CON_SALDO')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $summaryAfter = app(FinancialCounterpartySummaryService::class)
            ->forProvider((int) $this->user->empresa_id, $provider);
        $this->assertSame($summaryBefore['pending'], $summaryAfter['pending']);

        // Retrying the immutable original request remains valid after later allocations.
        $this->postJson('/api/v1/finanzas/movimientos', $paymentPayload)
            ->assertOk()
            ->assertJsonPath('meta.idempotent', true);

        $voidResponse = $this->postJson("/api/v1/finanzas/movimientos/{$paymentId}/anular", [
            'motivo' => 'Transferencia bancaria revertida',
        ])
            ->assertOk()
            ->assertJsonPath('data.aplicacion.estado', 'ANULADO')
            ->assertJsonPath('data.aplicacion.puede_aplicar', false)
            ->assertJsonPath('reversa.aplicacion.estado', 'REVERSA')
            ->assertJsonPath('reversa.aplicacion.puede_aplicar', false);
        $reverseId = $voidResponse->json('reversa.id');
        $this->assertDatabaseHas('comprobantes', [
            'id' => $firstPayable,
            'saldo_pendiente' => 5600,
            'estado' => 'PENDIENTE',
        ]);
        $this->assertDatabaseHas('comprobantes', [
            'id' => $secondPayable,
            'saldo_pendiente' => 300,
            'estado' => 'PENDIENTE',
        ]);

        foreach ([$paymentId, $reverseId] as $closedMovementId) {
            $this->postJson("/api/v1/finanzas/movimientos/{$closedMovementId}/aplicaciones", [
                'idempotency_key' => (string) Str::uuid(),
                'aplicaciones' => [[
                    'comprobante_id' => $firstPayable,
                    'importe_aplicado' => '10.00',
                ]],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('movimiento');
        }
    }

    public function test_manual_provider_credit_is_cash_neutral_strict_idempotent_and_requires_balance_permission(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR SALDO MANUAL', '20633333331');
        [, $ownAccount] = $this->ownAccount();
        $payable = $this->document('COMPRA', $provider, '100.00', 'CXP-SALDO-MANUAL-VALIDACION');
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_INICIAL',
            'cuenta_destino_id' => $ownAccount,
            'moneda' => 'PEN',
            'importe' => '500.00',
            'aplicaciones' => [],
        ])->assertCreated();

        $payload = [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_FAVOR_PROVEEDOR',
            'fecha_hora' => '2026-06-30 14:15:00',
            'proveedor_id' => $provider,
            'moneda' => 'PEN',
            'importe' => '150.00',
            'referencia' => 'APERTURA-PROV-001',
            'observaciones' => 'Saldo conciliado con el proveedor antes de iniciar el sistema.',
        ];

        $withoutNotes = $payload;
        $withoutNotes['idempotency_key'] = (string) Str::uuid();
        unset($withoutNotes['observaciones']);
        $this->postJson('/api/v1/finanzas/movimientos', $withoutNotes)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('observaciones');

        $invalidFields = [
            'cuenta_origen_id' => $ownAccount,
            'cuenta_destino_id' => $ownAccount,
            'metodo_pago_id' => $method,
            'aplicaciones' => [[
                'lado' => 'CXP',
                'comprobante_id' => $payable,
                'importe_aplicado' => '10.00',
            ]],
        ];
        foreach ($invalidFields as $field => $value) {
            $invalid = $payload;
            $invalid['idempotency_key'] = (string) Str::uuid();
            $invalid[$field] = $value;

            $this->postJson('/api/v1/finanzas/movimientos', $invalid)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }

        $limitedUser = User::factory()->create(['empresa_id' => $this->user->empresa_id]);
        $limitedRole = Role::query()->create([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'PAGOS_SIN_AJUSTES',
            'nombre' => 'Pagos sin ajustes de saldo',
        ]);
        $limitedRole->permissions()->attach(
            Permission::query()->where('codigo', 'PAGOS_REGISTRAR')->value('id')
        );
        $limitedUser->roles()->attach($limitedRole);

        try {
            app(FinancialMovementService::class)->register(
                (int) $this->user->empresa_id,
                $limitedUser,
                [...$payload, 'idempotency_key' => (string) Str::uuid()],
            );
            $this->fail('El saldo manual debio exigir el permiso SALDOS_AJUSTAR.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $response = $this->postJson('/api/v1/finanzas/movimientos', $payload)
            ->assertCreated()
            ->assertJsonPath('data.tipo', 'SALDO_FAVOR_PROVEEDOR')
            ->assertJsonPath('data.proveedor.id', $provider)
            ->assertJsonPath('data.cuenta_origen', null)
            ->assertJsonPath('data.cuenta_destino', null)
            ->assertJsonPath('data.metodo_pago', null)
            ->assertJsonPath('data.aplicacion.estado', 'SIN_APLICAR')
            ->assertJsonPath('data.aplicacion.importe_sin_aplicar', '150.00')
            ->assertJsonPath('meta.idempotent', false);
        $manualCreditId = $response->json('data.id');

        $this->postJson('/api/v1/finanzas/movimientos', $payload)
            ->assertOk()
            ->assertJsonPath('data.id', $manualCreditId)
            ->assertJsonPath('meta.idempotent', true);
        $this->postJson('/api/v1/finanzas/movimientos', [
            ...$payload,
            'observaciones' => 'La misma clave no puede describir otro saldo.',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.id', $ownAccount)
            ->assertJsonPath('data.0.saldo', '500.00')
            ->assertJsonPath('pagos_proveedores.realizados_por_empresa', '0.00')
            ->assertJsonPath('saldo_favor_proveedores.disponible', '150.00')
            ->assertJsonPath('saldo_favor_proveedores.originado_en_pagos', '0.00')
            ->assertJsonPath('saldo_favor_proveedores.registrado_manualmente', '150.00');
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.manual_credit', '150.00')
            ->assertJsonPath('data.paid_by_company', '0.00')
            ->assertJsonPath('data.unapplied', '150.00')
            ->assertJsonPath('data.favor_balance', '150.00');

        [, $providerAccount] = $this->externalAccount($provider);
        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_PROVEEDOR',
            'proveedor_id' => $provider,
            'cuenta_origen_id' => $ownAccount,
            'cuenta_destino_id' => $providerAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '50.00',
            'aplicaciones' => [],
        ])->assertCreated();

        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '450.00')
            ->assertJsonPath('pagos_proveedores.realizados_por_empresa', '50.00')
            ->assertJsonPath('saldo_favor_proveedores.disponible', '200.00')
            ->assertJsonPath('saldo_favor_proveedores.originado_en_pagos', '50.00')
            ->assertJsonPath('saldo_favor_proveedores.registrado_manualmente', '150.00');
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.manual_credit', '150.00')
            ->assertJsonPath('data.paid_by_company', '50.00')
            ->assertJsonPath('data.payments', '200.00')
            ->assertJsonPath('data.unapplied', '200.00')
            ->assertJsonPath('data.favor_balance', '200.00');

        $this->assertDatabaseCount('pagos', 3);
        $this->assertDatabaseHas('auditoria_eventos', [
            'empresa_id' => $this->user->empresa_id,
            'entidad' => 'pagos',
            'entidad_id' => (string) $manualCreditId,
            'accion' => 'REGISTRAR',
        ]);
    }

    public function test_manual_provider_credit_can_be_applied_partially_and_fully_to_its_own_currency_and_provider(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR APLICACION MANUAL', '20633333332');
        $otherProvider = $this->thirdParty('PROVEEDOR', 'OTRO PROVEEDOR MANUAL', '20633333333');
        $firstPayable = $this->document('COMPRA', $provider, '100.00', 'CXP-MANUAL-1');
        $secondPayable = $this->document('COMPRA', $provider, '50.00', 'CXP-MANUAL-2');
        $otherProviderPayable = $this->document('COMPRA', $otherProvider, '100.00', 'CXP-MANUAL-OTRO');
        $usdPayable = $this->document('COMPRA', $provider, '100.00', 'CXP-MANUAL-USD');
        DB::table('comprobantes')->where('id', $usdPayable)->update(['moneda' => 'USD']);

        $manualCreditId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_FAVOR_PROVEEDOR',
            'proveedor_id' => $provider,
            'moneda' => 'PEN',
            'importe' => '150.00',
            'observaciones' => 'Saldo historico confirmado por el proveedor.',
        ])->assertCreated()
            ->assertJsonPath('data.aplicacion.importe_sin_aplicar', '150.00')
            ->json('data.id');

        $this->getJson('/api/v1/finanzas/movimientos?aplicacion_estado=CON_SALDO')
            ->assertOk()
            ->assertJsonPath('data.0.id', $manualCreditId);
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.payable', '150.00')
            ->assertJsonPath('data.manual_credit', '150.00')
            ->assertJsonPath('data.unapplied', '150.00')
            ->assertJsonPath('data.favor_balance', '150.00')
            ->assertJsonPath('data.pending', '0.00');

        $this->postJson("/api/v1/finanzas/movimientos/{$manualCreditId}/aplicaciones", [
            'idempotency_key' => (string) Str::uuid(),
            'aplicaciones' => [[
                'comprobante_id' => $firstPayable,
                'importe_aplicado' => '60.00',
            ]],
        ])
            ->assertCreated()
            ->assertJsonPath('data.aplicacion.estado', 'PARCIAL')
            ->assertJsonPath('data.aplicacion.importe_aplicado', '60.00')
            ->assertJsonPath('data.aplicacion.importe_sin_aplicar', '90.00');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $firstPayable,
            'saldo_pendiente' => 40,
            'estado' => 'PARCIAL',
        ]);

        foreach ([$otherProviderPayable, $usdPayable] as $invalidPayable) {
            $this->postJson("/api/v1/finanzas/movimientos/{$manualCreditId}/aplicaciones", [
                'idempotency_key' => (string) Str::uuid(),
                'aplicaciones' => [[
                    'comprobante_id' => $invalidPayable,
                    'importe_aplicado' => '10.00',
                ]],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('aplicaciones.0.comprobante_id');
        }

        $this->assertDatabaseCount('pago_aplicacion_operaciones', 1);
        $this->assertDatabaseHas('pago_aplicaciones', [
            'pago_id' => $manualCreditId,
            'comprobante_id' => $firstPayable,
            'importe_aplicado' => 60,
        ]);

        $this->postJson("/api/v1/finanzas/movimientos/{$manualCreditId}/aplicaciones", [
            'idempotency_key' => (string) Str::uuid(),
            'aplicaciones' => [
                ['comprobante_id' => $firstPayable, 'importe_aplicado' => '40.00'],
                ['comprobante_id' => $secondPayable, 'importe_aplicado' => '50.00'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.aplicacion.estado', 'APLICADO')
            ->assertJsonPath('data.aplicacion.importe_aplicado', '150.00')
            ->assertJsonPath('data.aplicacion.importe_sin_aplicar', '0.00');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $firstPayable,
            'saldo_pendiente' => 0,
            'estado' => 'PAGADO',
        ]);
        $this->assertDatabaseHas('comprobantes', [
            'id' => $secondPayable,
            'saldo_pendiente' => 0,
            'estado' => 'PAGADO',
        ]);
        $this->getJson('/api/v1/finanzas/movimientos?aplicacion_estado=CON_SALDO')
            ->assertOk()
            ->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.payable', '0.00')
            ->assertJsonPath('data.manual_credit', '150.00')
            ->assertJsonPath('data.applied', '150.00')
            ->assertJsonPath('data.unapplied', '0.00')
            ->assertJsonPath('data.favor_balance', '0.00')
            ->assertJsonPath('data.pending', '0.00')
            ->assertJsonPath('data.paid_by_company', '0.00');
        $this->assertDatabaseHas('auditoria_eventos', [
            'empresa_id' => $this->user->empresa_id,
            'entidad' => 'pagos',
            'entidad_id' => (string) $manualCreditId,
            'accion' => 'APLICAR_SALDO_PROVEEDOR',
        ]);
    }

    public function test_voiding_an_applied_manual_provider_credit_restores_payables_without_touching_cash(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR REVERSA MANUAL', '20633333334');
        [, $ownAccount] = $this->ownAccount();
        $payable = $this->document('COMPRA', $provider, '100.00', 'CXP-REVERSA-MANUAL');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_INICIAL',
            'cuenta_destino_id' => $ownAccount,
            'moneda' => 'PEN',
            'importe' => '200.00',
            'aplicaciones' => [],
        ])->assertCreated();
        $manualCreditId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_FAVOR_PROVEEDOR',
            'proveedor_id' => $provider,
            'moneda' => 'PEN',
            'importe' => '100.00',
            'observaciones' => 'Saldo historico que debe reversarse por conciliacion.',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/finanzas/movimientos/{$manualCreditId}/aplicaciones", [
            'idempotency_key' => (string) Str::uuid(),
            'aplicaciones' => [[
                'comprobante_id' => $payable,
                'importe_aplicado' => '40.00',
            ]],
        ])->assertCreated();

        $voidResponse = $this->postJson("/api/v1/finanzas/movimientos/{$manualCreditId}/anular", [
            'motivo' => 'La conciliacion inicial contenia un saldo equivocado',
        ])
            ->assertOk()
            ->assertJsonPath('data.estado', 'ANULADO')
            ->assertJsonPath('data.aplicacion.estado', 'ANULADO')
            ->assertJsonPath('reversa.cuenta_origen', null)
            ->assertJsonPath('reversa.cuenta_destino', null)
            ->assertJsonPath('reversa.aplicacion.estado', 'REVERSA')
            ->assertJsonPath('meta.idempotent', false);
        $reverseId = $voidResponse->json('reversa.id');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $payable,
            'saldo_pendiente' => 100,
            'estado' => 'PENDIENTE',
        ]);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '200.00')
            ->assertJsonPath('pagos_proveedores.realizados_por_empresa', '0.00')
            ->assertJsonPath('saldo_favor_proveedores.disponible', '0.00')
            ->assertJsonPath('saldo_favor_proveedores.originado_en_pagos', '0.00')
            ->assertJsonPath('saldo_favor_proveedores.registrado_manualmente', '0.00');
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.manual_credit', '0.00')
            ->assertJsonPath('data.unapplied', '0.00')
            ->assertJsonPath('data.favor_balance', '0.00')
            ->assertJsonPath('data.paid_by_company', '0.00');
        $this->getJson('/api/v1/finanzas/movimientos?aplicacion_estado=CON_SALDO')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->postJson("/api/v1/finanzas/movimientos/{$manualCreditId}/anular", [
            'motivo' => 'Reintento de la misma anulacion',
        ])
            ->assertOk()
            ->assertJsonPath('reversa.id', $reverseId)
            ->assertJsonPath('meta.idempotent', true);

        foreach ([$manualCreditId, $reverseId] as $closedMovementId) {
            $this->postJson("/api/v1/finanzas/movimientos/{$closedMovementId}/aplicaciones", [
                'idempotency_key' => (string) Str::uuid(),
                'aplicaciones' => [[
                    'comprobante_id' => $payable,
                    'importe_aplicado' => '10.00',
                ]],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('movimiento');
        }

        $this->assertDatabaseCount('pagos', 3);
        $this->assertDatabaseHas('auditoria_eventos', [
            'empresa_id' => $this->user->empresa_id,
            'entidad' => 'pagos',
            'entidad_id' => (string) $manualCreditId,
            'accion' => 'ANULAR',
        ]);
    }

    public function test_later_provider_payment_application_is_atomic_and_validates_the_debt_owner(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR APLICACIÓN', '20622222221');
        $otherProvider = $this->thirdParty('PROVEEDOR', 'OTRO PROVEEDOR', '20622222222');
        [, $ownAccount] = $this->ownAccount();
        [, $providerAccount] = $this->externalAccount($provider);
        $ownPayable = $this->document('COMPRA', $provider, '100.00', 'CXP-APLICABLE');
        $foreignPayable = $this->document('COMPRA', $otherProvider, '100.00', 'CXP-OTRO');
        $draftPayable = $this->document('COMPRA', $provider, '100.00', 'CXP-BORRADOR');
        $otherCurrencyPayable = $this->document('COMPRA', $provider, '100.00', 'CXP-USD');
        DB::table('comprobantes')->where('id', $draftPayable)->update(['estado' => 'BORRADOR']);
        DB::table('comprobantes')->where('id', $otherCurrencyPayable)->update(['moneda' => 'USD']);
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_INICIAL',
            'cuenta_destino_id' => $ownAccount,
            'moneda' => 'PEN',
            'importe' => '100.00',
            'aplicaciones' => [],
        ])->assertCreated();
        $paymentId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_PROVEEDOR',
            'proveedor_id' => $provider,
            'cuenta_origen_id' => $ownAccount,
            'cuenta_destino_id' => $providerAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '100.00',
            'aplicaciones' => [],
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones", [
            'idempotency_key' => (string) Str::uuid(),
            'aplicaciones' => [
                ['comprobante_id' => $ownPayable, 'importe_aplicado' => '40.00'],
                ['comprobante_id' => $foreignPayable, 'importe_aplicado' => '10.00'],
            ],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('aplicaciones.1.comprobante_id');

        $this->assertDatabaseMissing('pago_aplicaciones', ['pago_id' => $paymentId]);
        $this->assertDatabaseCount('pago_aplicacion_operaciones', 0);
        $this->assertDatabaseHas('comprobantes', [
            'id' => $ownPayable,
            'saldo_pendiente' => 100,
            'estado' => 'PENDIENTE',
        ]);

        $this->postJson("/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones", [
            'idempotency_key' => (string) Str::uuid(),
            'aplicaciones' => [[
                'comprobante_id' => $ownPayable,
                'importe_aplicado' => '101.00',
            ]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('aplicaciones');

        foreach ([$draftPayable, $otherCurrencyPayable] as $invalidPayable) {
            $this->postJson("/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones", [
                'idempotency_key' => (string) Str::uuid(),
                'aplicaciones' => [[
                    'comprobante_id' => $invalidPayable,
                    'importe_aplicado' => '10.00',
                ]],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('aplicaciones.0.comprobante_id');
        }

        $financeModuleId = Permission::query()
            ->where('codigo', 'MODULO_FINANZAS')
            ->value('id');
        foreach ($this->user->roles()->get() as $role) {
            $role->permissions()->detach($financeModuleId);
        }
        $this->postJson("/api/v1/finanzas/movimientos/{$paymentId}/aplicaciones", [
            'idempotency_key' => (string) Str::uuid(),
            'aplicaciones' => [[
                'comprobante_id' => $ownPayable,
                'importe_aplicado' => '10.00',
            ]],
        ])->assertForbidden();
    }

    public function test_an_income_cannot_be_voided_after_its_funds_were_spent(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE FONDOS USADOS', '10999999');
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR FONDOS USADOS', '20999999999');
        [, $account] = $this->ownAccount();
        [, $providerAccount] = $this->externalAccount($provider);
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');

        $collectionId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'COBRO_CLIENTE',
            'cliente_id' => $client,
            'cuenta_destino_id' => $account,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '100.00',
            'aplicaciones' => [],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_PROVEEDOR',
            'proveedor_id' => $provider,
            'cuenta_origen_id' => $account,
            'cuenta_destino_id' => $providerAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '100.00',
            'aplicaciones' => [],
        ])->assertCreated();

        $this->postJson("/api/v1/finanzas/movimientos/{$collectionId}/anular", [
            'motivo' => 'El ingreso ya fue utilizado',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('importe');

        $this->assertDatabaseHas('pagos', [
            'id' => $collectionId,
            'estado' => 'REGISTRADO',
        ]);
        $this->assertDatabaseCount('pagos', 2);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '0.00');
    }

    public function test_an_idempotency_uuid_cannot_be_reused_with_a_different_reference(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE IDEMPOTENCIA', '10777777');
        [, $account] = $this->ownAccount();
        $document = $this->document('VENTA', $client, '50.00', 'CXC-IDEMPOTENCIA');
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');
        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key,
            'tipo' => 'COBRO_CLIENTE',
            'cliente_id' => $client,
            'cuenta_destino_id' => $account,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '20.00',
            'referencia' => 'REF-ORIGINAL',
            'aplicaciones' => [[
                'lado' => 'CXC',
                'comprobante_id' => $document,
                'importe_aplicado' => '20.00',
            ]],
        ];

        $this->postJson('/api/v1/finanzas/movimientos', $payload)->assertCreated();
        $this->postJson('/api/v1/finanzas/movimientos', [
            ...$payload,
            'referencia' => 'REF-DIFERENTE',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');

        $this->assertDatabaseCount('pagos', 1);
        $this->assertDatabaseHas('pagos', [
            'idempotency_key' => $key,
            'referencia' => 'REF-ORIGINAL',
        ]);
        $this->assertDatabaseHas('comprobantes', [
            'id' => $document,
            'saldo_pendiente' => 30,
        ]);
    }

    public function test_direct_customer_payment_reduces_both_sides_without_increasing_own_cash(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE DIRECTO', '10222222');
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR DIRECTO', '20222222222');
        [, $ownAccount] = $this->ownAccount();
        [, $externalAccount] = $this->externalAccount($provider);
        $receivable = $this->document('VENTA', $client, '100.00', 'CXC-DIRECTO');
        $payable = $this->document('COMPRA', $provider, '80.00', 'CXP-DIRECTO');
        $method = DB::table('metodos_pago')->where('codigo', 'DEPOSITO')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_DIRECTO',
            'cliente_id' => $client,
            'proveedor_id' => $provider,
            'cuenta_destino_id' => $externalAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '50.00',
            'referencia' => 'OP-500',
            'aplicaciones' => [
                ['lado' => 'CXC', 'comprobante_id' => $receivable, 'importe_aplicado' => '50.00'],
                ['lado' => 'CXP', 'comprobante_id' => $payable, 'importe_aplicado' => '50.00'],
            ],
        ])->assertCreated();

        $this->assertDatabaseHas('comprobantes', ['id' => $receivable, 'saldo_pendiente' => '50']);
        $this->assertDatabaseHas('comprobantes', ['id' => $payable, 'saldo_pendiente' => '30']);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.id', $ownAccount)
            ->assertJsonPath('data.0.saldo', '0.00')
            ->assertJsonPath('pagos_proveedores.directos_clientes', '50.00');
    }

    public function test_direct_customer_payment_can_be_registered_without_existing_debts(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE DIRECTO SIN DEUDA', '10222223');
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR DIRECTO SIN DEUDA', '20222222223');
        [, $externalAccount] = $this->externalAccount($provider);
        $method = DB::table('metodos_pago')->where('codigo', 'DEPOSITO')->value('id');
        $payload = [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_DIRECTO',
            'cliente_id' => $client,
            'proveedor_id' => $provider,
            'cuenta_destino_id' => $externalAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '50.00',
            'referencia' => 'OP-SIN-DEUDAS',
            'aplicaciones' => [],
        ];

        $this->postJson('/api/v1/finanzas/movimientos', $payload)
            ->assertCreated()
            ->assertJsonPath('data.tipo', 'PAGO_DIRECTO')
            ->assertJsonPath('data.direccion', 'DIRECTO')
            ->assertJsonCount(0, 'data.aplicaciones');
        $this->postJson('/api/v1/finanzas/movimientos', $payload)
            ->assertOk()
            ->assertJsonPath('meta.idempotent', true);

        $this->assertDatabaseCount('pagos', 1);
        $this->assertDatabaseCount('pago_aplicaciones', 0);
        $this->getJson("/api/v1/finanzas/clientes/{$client}/resumen")
            ->assertOk()
            ->assertJsonPath('data.payments', '50.00')
            ->assertJsonPath('data.unapplied', '50.00');
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.paid_directly_by_clients', '50.00')
            ->assertJsonPath('data.unapplied', '50.00');
    }

    public function test_direct_customer_payment_can_apply_each_known_portfolio_independently(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE DIRECTO PARCIAL', '10222224');
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR DIRECTO PARCIAL', '20222222224');
        [, $externalAccount] = $this->externalAccount($provider);
        $receivable = $this->document('VENTA', $client, '100.00', 'CXC-DIRECTO-PARCIAL');
        $payable = $this->document('COMPRA', $provider, '100.00', 'CXP-DIRECTO-PARCIAL');
        $method = DB::table('metodos_pago')->where('codigo', 'DEPOSITO')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_DIRECTO',
            'cliente_id' => $client,
            'proveedor_id' => $provider,
            'cuenta_destino_id' => $externalAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '50.00',
            'referencia' => 'OP-PARCIAL',
            'aplicaciones' => [
                ['lado' => 'CXC', 'comprobante_id' => $receivable, 'importe_aplicado' => '50.00'],
                ['lado' => 'CXP', 'comprobante_id' => $payable, 'importe_aplicado' => '40.00'],
            ],
        ])->assertCreated();

        $this->assertDatabaseHas('comprobantes', ['id' => $receivable, 'saldo_pendiente' => '50']);
        $this->assertDatabaseHas('comprobantes', ['id' => $payable, 'saldo_pendiente' => '60']);
        $this->getJson("/api/v1/finanzas/clientes/{$client}/resumen")
            ->assertOk()
            ->assertJsonPath('data.unapplied', '0.00');
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.unapplied', '10.00');
    }

    public function test_void_creates_reversal_restores_payable_and_nets_own_balance(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR REVERSA', '20333333333');
        [, $account] = $this->ownAccount();
        [, $providerAccount] = $this->externalAccount($provider);
        $payable = $this->document('COMPRA', $provider, '80.00', 'CXP-REVERSA');
        $method = DB::table('metodos_pago')->where('codigo', 'TRANSFERENCIA')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_INICIAL',
            'cuenta_destino_id' => $account,
            'moneda' => 'PEN',
            'importe' => '200.00',
            'aplicaciones' => [],
        ])->assertCreated();
        $paymentId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'PAGO_PROVEEDOR',
            'proveedor_id' => $provider,
            'cuenta_origen_id' => $account,
            'cuenta_destino_id' => $providerAccount,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '40.00',
            'referencia' => 'TRX-40',
            'aplicaciones' => [[
                'lado' => 'CXP',
                'comprobante_id' => $payable,
                'importe_aplicado' => '40.00',
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.direccion', 'EGRESO')
            ->json('data.id');

        $this->postJson("/api/v1/finanzas/movimientos/{$paymentId}/anular", [
            'motivo' => 'Transferencia bancaria rechazada',
        ])->assertOk()
            ->assertJsonPath('data.estado', 'ANULADO')
            ->assertJsonPath('reversa.reversa_de_pago_id', $paymentId)
            ->assertJsonPath('reversa.direccion', 'INGRESO');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $payable,
            'saldo_pendiente' => '80',
            'estado' => 'PENDIENTE',
        ]);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '200.00')
            ->assertJsonPath('pagos_proveedores.realizados_por_empresa', '0.00');
    }

    public function test_customer_credit_can_be_refunded_and_the_refund_can_be_reversed(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE REEMBOLSO', '10888888');
        [, $account] = $this->ownAccount();
        $credit = $this->document('VENTA', $client, '30.00', 'ABONO-REEMBOLSO', 'ABONO');
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'SALDO_INICIAL',
            'cuenta_destino_id' => $account,
            'moneda' => 'PEN',
            'importe' => '50.00',
            'aplicaciones' => [],
        ])->assertCreated();

        $refundId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'REEMBOLSO_CLIENTE',
            'cliente_id' => $client,
            'cuenta_origen_id' => $account,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '20.00',
            'aplicaciones' => [[
                'lado' => 'CXC',
                'comprobante_id' => $credit,
                'importe_aplicado' => '20.00',
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.tipo', 'REEMBOLSO_CLIENTE')
            ->assertJsonPath('data.direccion', 'EGRESO')
            ->json('data.id');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $credit,
            'saldo_pendiente' => 10,
            'estado' => 'PARCIAL',
        ]);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '30.00');
        $this->getJson('/api/v1/finanzas/movimientos?tipo=REEMBOLSO_CLIENTE')
            ->assertOk()
            ->assertJsonPath('data.0.id', $refundId);

        $voidResponse = $this->postJson("/api/v1/finanzas/movimientos/{$refundId}/anular", [
            'motivo' => 'El cliente no recibio el efectivo',
        ])->assertOk()
            ->assertJsonPath('data.estado', 'ANULADO')
            ->assertJsonPath('reversa.reversa_de_pago_id', $refundId)
            ->assertJsonPath('reversa.direccion', 'INGRESO')
            ->assertJsonPath('meta.idempotent', false);
        $reverseId = $voidResponse->json('reversa.id');

        $this->postJson("/api/v1/finanzas/movimientos/{$refundId}/anular", [
            'motivo' => 'Reintento de la misma anulacion',
        ])->assertOk()
            ->assertJsonPath('reversa.id', $reverseId)
            ->assertJsonPath('meta.idempotent', true);

        $this->postJson("/api/v1/finanzas/movimientos/{$reverseId}/anular", [
            'motivo' => 'Una reversa no puede anularse',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('movimiento');

        $this->assertDatabaseHas('comprobantes', [
            'id' => $credit,
            'saldo_pendiente' => 30,
            'estado' => 'PENDIENTE',
        ]);
        $this->getJson('/api/v1/finanzas/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.saldo', '50.00');
    }

    public function test_provider_financial_summary_is_protected_and_preserves_three_weight_decimals(): void
    {
        $provider = $this->thirdParty('PROVEEDOR', 'PROVEEDOR RESUMEN', '20777777777');
        $this->createPendingPurchaseCost($provider, '10.123');
        $this->document('COMPRA', $provider, '40.00', 'RESUMEN-PEN');
        $usdDocument = $this->document('COMPRA', $provider, '60.00', 'RESUMEN-USD');
        DB::table('comprobantes')->where('id', $usdDocument)->update(['moneda' => 'USD']);

        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertOk()
            ->assertJsonPath('data.currency', 'PEN')
            ->assertJsonPath('data.documented', '40.00')
            ->assertJsonPath('data.pending_costs.count', 1)
            ->assertJsonPath('data.pending_costs.weight_kg', '10.123');

        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen?moneda=usd")
            ->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.documented', '60.00')
            ->assertJsonPath('data.pending', '60.00');

        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen?moneda=US")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('moneda');
        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen?moneda[]=USD")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('moneda');

        config()->set('directory.public_access', true);
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/v1/finanzas/proveedores/{$provider}/resumen")
            ->assertUnauthorized();
    }

    public function test_portfolio_accounts_for_credit_documents_with_a_negative_sign(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE CREDITO', '10444444');
        $this->document('VENTA', $client, '100.00', 'CARGO-CXC');
        $this->document('VENTA', $client, '25.00', 'ABONO-CXC', 'ABONO');

        $this->getJson('/api/v1/finanzas/cartera?lado=CXC')
            ->assertOk()
            ->assertJsonPath('resumen.cargos_pendientes', '100.00')
            ->assertJsonPath('resumen.abonos_pendientes', '25.00')
            ->assertJsonPath('resumen.saldo_neto', '75.00');
    }

    /** @return array{int, int} */
    public function test_registered_movement_metadata_can_be_edited_without_changing_accounting_values(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE EDICION', '10999991');
        [, $account] = $this->ownAccount();
        $document = $this->document('VENTA', $client, '75.00', 'CXC-EDIT');
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');
        $paymentId = $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'COBRO_CLIENTE',
            'cliente_id' => $client,
            'cuenta_destino_id' => $account,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '25.00',
            'aplicaciones' => [[
                'lado' => 'CXC',
                'comprobante_id' => $document,
                'importe_aplicado' => '25.00',
            ]],
        ])->assertCreated()->json('data.id');

        $this->putJson("/api/v1/finanzas/movimientos/{$paymentId}", [
            'fecha_hora' => '2026-07-20 14:30:00',
            'referencia' => 'REF-CORREGIDA',
            'observaciones' => 'Se corrigió el número entregado por caja.',
        ])->assertOk()
            ->assertJsonPath('data.importe', '25.00')
            ->assertJsonPath('data.referencia', 'REF-CORREGIDA');

        $this->assertDatabaseHas('pago_aplicaciones', [
            'pago_id' => $paymentId,
            'comprobante_id' => $document,
            'importe_aplicado' => '25',
        ]);
        $this->assertDatabaseHas('auditoria_eventos', [
            'empresa_id' => $this->user->empresa_id,
            'entidad' => 'pagos',
            'entidad_id' => (string) $paymentId,
            'accion' => 'EDITAR_DATOS',
        ]);
    }

    public function test_manual_customer_debt_can_be_listed_edited_and_voided_only_while_unapplied(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE SALDO ANTERIOR', '10999992');
        $otherClient = $this->thirdParty('CLIENTE', 'CLIENTE SALDO CORREGIDO', '10999993');
        $debtId = $this->postJson('/api/v1/finanzas/deudas-clientes', [
            'idempotency_key' => (string) Str::uuid(),
            'cliente_id' => $client,
            'fecha_emision' => today()->subDay()->toDateString(),
            'moneda' => 'PEN',
            'importe' => '120.00',
            'detalle' => 'Saldo cargado inicialmente',
        ])->assertCreated()->json('data.id');

        $this->getJson('/api/v1/finanzas/deudas-clientes?buscar=SALDO')
            ->assertOk()
            ->assertJsonPath('data.0.id', $debtId)
            ->assertJsonPath('data.0.puede_editar', true);

        $this->putJson("/api/v1/finanzas/deudas-clientes/{$debtId}", [
            'cliente_id' => $otherClient,
            'fecha_emision' => today()->toDateString(),
            'moneda' => 'PEN',
            'importe' => '135.00',
            'detalle' => 'Saldo anterior corregido',
        ])->assertOk()
            ->assertJsonPath('data.total', '135.00')
            ->assertJsonPath('data.saldo_pendiente', '135.00')
            ->assertJsonPath('data.cliente.id', $otherClient);

        $this->postJson("/api/v1/finanzas/deudas-clientes/{$debtId}/anular", [
            'motivo' => 'El saldo correspondía a otro periodo',
        ])->assertOk()
            ->assertJsonPath('data.estado', 'ANULADO')
            ->assertJsonPath('data.saldo_pendiente', '0.00');

        $this->assertDatabaseHas('auditoria_eventos', [
            'entidad' => 'comprobantes',
            'entidad_id' => (string) $debtId,
            'accion' => 'EDITAR_DEUDA_ANTERIOR',
        ]);
        $this->assertDatabaseHas('auditoria_eventos', [
            'entidad' => 'comprobantes',
            'entidad_id' => (string) $debtId,
            'accion' => 'ANULAR_DEUDA_ANTERIOR',
        ]);
    }

    public function test_manual_customer_debt_with_collections_allows_safe_amount_and_detail_corrections(): void
    {
        $client = $this->thirdParty('CLIENTE', 'CLIENTE DEUDA PARCIAL', '10999994');
        [, $account] = $this->ownAccount();
        $method = DB::table('metodos_pago')->where('codigo', 'EFECTIVO')->value('id');
        $debtId = $this->postJson('/api/v1/finanzas/deudas-clientes', [
            'idempotency_key' => (string) Str::uuid(),
            'cliente_id' => $client,
            'fecha_emision' => today()->subDay()->toDateString(),
            'moneda' => 'PEN',
            'importe' => '120.00',
            'detalle' => 'Saldo manual con error',
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/v1/finanzas/movimientos', [
            'idempotency_key' => (string) Str::uuid(),
            'tipo' => 'COBRO_CLIENTE',
            'cliente_id' => $client,
            'cuenta_destino_id' => $account,
            'metodo_pago_id' => $method,
            'moneda' => 'PEN',
            'importe' => '40.00',
            'aplicaciones' => [[
                'lado' => 'CXC',
                'comprobante_id' => $debtId,
                'importe_aplicado' => '40.00',
            ]],
        ])->assertCreated();

        $this->putJson("/api/v1/finanzas/deudas-clientes/{$debtId}", [
            'cliente_id' => $client,
            'fecha_emision' => today()->toDateString(),
            'moneda' => 'PEN',
            'importe' => '150.00',
            'detalle' => 'Saldo corregido después de un abono',
        ])->assertOk()
            ->assertJsonPath('data.total', '150.00')
            ->assertJsonPath('data.saldo_pendiente', '110.00')
            ->assertJsonPath('data.estado', 'PARCIAL')
            ->assertJsonPath('data.puede_editar', true)
            ->assertJsonPath('data.puede_anular', false);

        $this->putJson("/api/v1/finanzas/deudas-clientes/{$debtId}", [
            'cliente_id' => $client,
            'fecha_emision' => today()->toDateString(),
            'moneda' => 'PEN',
            'importe' => '30.00',
            'detalle' => 'Importe inválido',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('importe');

        $this->postJson("/api/v1/finanzas/deudas-clientes/{$debtId}/anular", [
            'motivo' => 'Intento de anulación con abono',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('deuda');
    }

    private function ownAccount(): array
    {
        $entity = $this->entity('PROPIA', null, 'EMPRESA PROPIA '.Str::random(5));

        return [$entity, $this->account($entity, 'CAJA '.Str::random(5))];
    }

    /** @return array{int, int} */
    private function externalAccount(int $provider): array
    {
        $entity = $this->entity('EXTERNA', $provider, 'EMPRESA EXTERNA '.Str::random(5));

        return [$entity, $this->account($entity, 'CUENTA EXTERNA '.Str::random(5))];
    }

    private function entity(string $type, ?int $provider, string $name): int
    {
        return DB::table('entidades_financieras')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tipo' => $type,
            'proveedor_id' => $provider,
            'razon_social' => $name,
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function account(int $entity, string $alias): int
    {
        return DB::table('cuentas_financieras')->insertGetId([
            'entidad_financiera_id' => $entity,
            'tipo' => 'CAJA',
            'alias' => $alias,
            'moneda' => 'PEN',
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function thirdParty(string $role, string $name, string $document): int
    {
        $id = DB::table('terceros')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tipo_documento' => strlen($document) === 11 ? 'RUC' : 'DNI',
            'numero_documento' => $document,
            'nombre_razon_social' => $name,
            'direccion' => 'SIN DIRECCION',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tercero_roles')->insert([
            'tercero_id' => $id,
            'rol' => $role,
            'created_at' => now(),
        ]);

        return $id;
    }

    private function turkeyLine(int $documentId, string $amount): void
    {
        DB::table('comprobante_detalles')->insert([
            'comprobante_id' => $documentId,
            'tipo_pollo_id' => TipoPollo::query()->where('codigo', TipoPollo::TURKEY)->firstOrFail()->id,
            'descripcion' => 'Pavo',
            'subtotal' => $amount,
        ]);
    }

    private function document(
        string $operation,
        ?int $thirdParty,
        string $amount,
        string $originKey,
        string $nature = 'CARGO',
    ): int {
        return DB::table('comprobantes')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'tercero_id' => $thirdParty,
            'operacion' => $operation,
            'naturaleza' => $nature,
            'tipo_documento' => 'INTERNO',
            'codigo' => 'DOC-'.Str::random(10),
            'origen_codigo' => 'TEST',
            'origen_clave' => $originKey,
            'fecha_emision' => today(),
            'fecha_vencimiento' => today()->addDays(7),
            'moneda' => 'PEN',
            'subtotal' => $amount,
            'impuesto' => '0.00',
            'total' => $amount,
            'saldo_pendiente' => $amount,
            'estado' => 'PENDIENTE',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createPendingPurchaseCost(int $provider, string $weight): void
    {
        $branch = DB::table('sucursales')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'codigo' => 'FIN-'.Str::upper(Str::random(6)),
            'nombre' => 'Sucursal resumen financiero',
            'zona_horaria' => 'America/Bogota',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $journey = DB::table('jornadas_operativas')->insertGetId([
            'sucursal_id' => $branch,
            'fecha_operativa' => now()->toDateString(),
            'estado' => 'CERRADA',
            'abierta_por' => $this->user->id,
            'inicio_at' => now()->subHours(2),
            'cierre_programado_at' => now()->subHour(),
            'cerrada_por' => $this->user->id,
            'cerrada_at' => now(),
        ]);
        $ticket = DB::table('tickets_despacho')->insertGetId([
            'jornada_id' => $journey,
            'codigo' => 'T-RESUMEN-'.Str::upper(Str::random(6)),
            'canal' => 'MAYORISTA',
            'tipo_operacion' => 'DESPACHO',
            'estado' => 'CERRADO',
            'cerrado_por' => $this->user->id,
            'cerrado_at' => now(),
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $type = DB::table('tipos_pollo')->insertGetId([
            'codigo' => 'FIN_RESUMEN_'.Str::upper(Str::random(5)),
            'nombre' => 'Pollo resumen financiero',
            'permite_despacho' => true,
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $weighing = DB::table('pesadas')->insertGetId([
            'ticket_id' => $ticket,
            'numero' => 1,
            'tipo_pollo_id' => $type,
            'condicion_pollo' => 'VIVO',
            'sexo' => 'MACHO',
            'proveedor_origen_id' => $provider,
            'origen_peso' => 'MANUAL',
            'cantidad_aves' => 10,
            'peso_leido_kg' => $weight,
            'peso_bruto_kg' => $weight,
            'tara_total_kg' => 0,
            'peso_neto_kg' => $weight,
            'pesada_at' => now(),
            'estado' => 'ACTIVA',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('costos_compra_pesadas')->insert([
            'pesada_id' => $weighing,
            'proveedor_id' => $provider,
            'precio_historial_id' => null,
            'precio_kg' => 0,
            'peso_kg' => $weight,
            'importe' => 0,
            'estado' => 'PENDIENTE',
            'origen' => 'SIN_PRECIO',
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
