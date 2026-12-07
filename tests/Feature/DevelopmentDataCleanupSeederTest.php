<?php

namespace Tests\Feature;

use App\Models\Conductor;
use App\Models\Tercero;
use App\Models\TerceroRole;
use App\Models\User;
use App\Models\Vehiculo;
use Database\Seeders\DevelopmentDataCleanupSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class DevelopmentDataCleanupSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_cleans_development_data_and_preserves_requested_master_records(): void
    {
        $records = $this->createDevelopmentScenario();
        DB::table('logos_ticket')->insert(['empresa_id' => $records['company_id'], 'ancho_mm' => 35]);
        DB::table('capturas_minoristas')->insert([
            'captura_id' => (string) Str::uuid(),
            'ticket_id' => DB::table('tickets_despacho')->value('id'),
            'numero' => 1,
        ]);
        DB::table('modulos_sistema')
            ->where('codigo', 'MODULO_FINANZAS')
            ->update(['activo' => false]);

        foreach (DevelopmentDataCleanupSeeder::TABLES_TO_CLEAN as $table) {
            $this->assertGreaterThan(
                0,
                DB::table($table)->count(),
                "El escenario debe poblar la tabla {$table} antes de probar la limpieza."
            );
        }

        $this->seed(DevelopmentDataCleanupSeeder::class);

        foreach (DevelopmentDataCleanupSeeder::TABLES_TO_CLEAN as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        $this->assertDatabaseHas('usuarios', ['id' => $records['user_id']]);
        $this->assertDatabaseHas('empresas', ['id' => $records['company_id']]);
        $this->assertDatabaseHas('logos_ticket', ['empresa_id' => $records['company_id'], 'ancho_mm' => 35]);
        $this->assertDatabaseCount('capturas_minoristas', 0);
        $this->assertDatabaseHas('entidades_financieras', ['id' => $records['financial_entity_id']]);
        $this->assertDatabaseHas('cuentas_financieras', [
            'id' => $records['financial_account_id'],
            'entidad_financiera_id' => $records['financial_entity_id'],
        ]);
        $this->assertDatabaseHas('cobradores', ['id' => $records['collector_id']]);
        $this->assertDatabaseHas('terceros', ['id' => $records['client_id']]);
        $this->assertDatabaseHas('terceros', ['id' => $records['provider_id']]);
        $this->assertDatabaseHas('tercero_roles', [
            'tercero_id' => $records['client_id'],
            'rol' => TerceroRole::CLIENT,
        ]);
        $this->assertDatabaseHas('tercero_roles', [
            'tercero_id' => $records['provider_id'],
            'rol' => TerceroRole::PROVIDER,
        ]);
        $this->assertDatabaseHas('conductores', ['id' => $records['driver_id']]);
        $this->assertDatabaseHas('vehiculos', ['id' => $records['truck_id']]);
        $this->assertDatabaseHas('proveedor_vehiculos', [
            'id' => $records['assignment_id'],
            'proveedor_id' => $records['provider_id'],
            'vehiculo_id' => $records['truck_id'],
        ]);
        $this->assertDatabaseHas('tipos_pollo', ['id' => $records['chicken_type_id']]);
        $this->assertDatabaseHas('modulos_sistema', [
            'codigo' => 'MODULO_FINANZAS',
            'activo' => false,
        ]);

        // A second run must be safe when every target table is already empty.
        $this->seed(DevelopmentDataCleanupSeeder::class);
        foreach (DevelopmentDataCleanupSeeder::TABLES_TO_CLEAN as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_every_database_table_is_explicitly_classified_for_cleanup_or_preservation(): void
    {
        $actualTables = collect(Schema::getTableListing())
            ->map(fn (string $table): string => str($table)->afterLast('.')->toString())
            ->reject(fn (string $table): bool => str_starts_with($table, 'sqlite_'))
            ->sort()
            ->values()
            ->all();
        $classifiedTables = collect([
            ...DevelopmentDataCleanupSeeder::TABLES_TO_CLEAN,
            'capturas_minoristas', // Se eliminan en cascada al limpiar tickets_despacho.
            ...DevelopmentDataCleanupSeeder::PRESERVED_TABLES,
        ])->sort()->values()->all();

        $this->assertSame($actualTables, $classifiedTables);
    }

    public function test_it_refuses_to_delete_data_outside_local_or_testing(): void
    {
        $user = User::factory()->create();
        $auditId = DB::table('auditoria_eventos')->insertGetId([
            'empresa_id' => $user->empresa_id,
            'usuario_id' => $user->id,
            'entidad' => 'PRUEBA',
            'entidad_id' => '1',
            'accion' => 'CREAR',
            'created_at' => now(),
        ]);
        $originalEnvironment = $this->app->environment();

        try {
            $this->app->instance('env', 'production');

            try {
                (new DevelopmentDataCleanupSeeder)->run();
                $this->fail('El seeder debió rechazar la ejecución en producción.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('local o testing', $exception->getMessage());
            }
        } finally {
            $this->app->instance('env', $originalEnvironment);
        }

        $this->assertDatabaseHas('auditoria_eventos', ['id' => $auditId]);
    }

    /**
     * @return array<string, int>
     */
    private function createDevelopmentScenario(): array
    {
        $user = User::factory()->create();
        $companyId = (int) $user->empresa_id;
        $now = now();
        $branchId = DB::table('sucursales')->insertGetId([
            'empresa_id' => $companyId,
            'codigo' => 'PRINCIPAL',
            'nombre' => 'Sucursal principal',
            'zona_horaria' => 'America/Lima',
            'estado' => 'ACTIVO',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $client = Tercero::query()->create([
            'empresa_id' => $companyId,
            'tipo_documento' => 'DNI',
            'numero_documento' => '10000001',
            'nombre_razon_social' => 'CLIENTE CONSERVADO',
            'direccion' => 'Dirección cliente',
            'estado' => 'ACTIVO',
        ]);
        $client->roles()->create(['rol' => TerceroRole::CLIENT]);

        $provider = Tercero::query()->create([
            'empresa_id' => $companyId,
            'tipo_documento' => 'RUC',
            'numero_documento' => '20100000001',
            'nombre_razon_social' => 'PROVEEDOR CONSERVADO',
            'direccion' => 'Dirección proveedor',
            'estado' => 'ACTIVO',
        ]);
        $provider->roles()->create(['rol' => TerceroRole::PROVIDER]);

        $driver = Conductor::query()->create([
            'empresa_id' => $companyId,
            'nombre_completo' => 'CHOFER CONSERVADO',
            'tipo_documento' => 'DNI',
            'numero_documento' => '20000001',
            'estado' => 'ACTIVO',
        ]);
        $truck = Vehiculo::query()->create([
            'empresa_id' => $companyId,
            'placa' => 'PRU-001',
            'estado' => 'ACTIVO',
        ]);
        $assignmentId = DB::table('proveedor_vehiculos')->insertGetId([
            'proveedor_id' => $provider->id,
            'vehiculo_id' => $truck->id,
            'vigente_desde' => today(),
            'estado' => 'ACTIVO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $chickenTypeId = DB::table('tipos_pollo')->insertGetId([
            'codigo' => 'POLLO_PRUEBA',
            'nombre' => 'Pollo de prueba',
            'permite_despacho' => true,
            'estado' => 'ACTIVO',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $dispatchProductId = DB::table('productos_despacho')->insertGetId([
            'empresa_id' => $companyId,
            'nombre' => 'Producto de prueba conservado',
            'nombre_normalizado' => 'PRODUCTO DE PRUEBA CONSERVADO',
            'modo_precio' => 'POR_KG',
            'precio_venta' => 4,
            'merma_gramos_unidad' => 100,
            'estado' => 'ACTIVO',
            'created_by' => $user->id,
            'updated_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $cageTypeId = DB::table('tipos_java')->insertGetId([
            'codigo' => 'JAVA_PRUEBA',
            'nombre' => 'Java de prueba',
            'peso_kg' => 7,
            'estado' => 'ACTIVO',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $warehouseId = DB::table('almacenes')->insertGetId([
            'sucursal_id' => $branchId,
            'codigo' => 'ALMACEN_PRUEBA',
            'nombre' => 'Almacén de prueba',
            'permite_stock_negativo' => false,
            'estado' => 'ACTIVO',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $scaleId = DB::table('balanzas')->insertGetId([
            'sucursal_id' => $branchId,
            'codigo' => 'BALANZA_PRUEBA',
            'nombre' => 'Balanza de prueba',
            'estado' => 'ACTIVO',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $priceListId = DB::table('listas_precios')->insertGetId([
            'empresa_id' => $companyId,
            'tercero_id' => $provider->id,
            'codigo' => 'PROVEEDOR-PRUEBA',
            'nombre' => 'Precios proveedor prueba',
            'operacion' => 'COMPRA',
            'estado' => 'ACTIVO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $firstPriceId = DB::table('precios_historial')->insertGetId([
            'lista_precio_id' => $priceListId,
            'tipo_pollo_id' => $chickenTypeId,
            'precio_kg' => 8.5,
            'vigente_desde' => $now->copy()->subDay(),
            'vigente_hasta' => $now,
            'registrado_por' => $user->id,
            'created_at' => $now,
        ]);
        $currentPriceId = DB::table('precios_historial')->insertGetId([
            'lista_precio_id' => $priceListId,
            'tipo_pollo_id' => $chickenTypeId,
            'precio_kg' => 9,
            'vigente_desde' => $now,
            'reemplaza_precio_id' => $firstPriceId,
            'registrado_por' => $user->id,
            'created_at' => $now,
        ]);

        $entityId = DB::table('entidades_financieras')->insertGetId([
            'empresa_id' => $companyId,
            'tipo' => 'PROPIA',
            'razon_social' => 'Caja de prueba',
            'estado' => 'ACTIVO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $accountId = DB::table('cuentas_financieras')->insertGetId([
            'entidad_financiera_id' => $entityId,
            'tipo' => 'CAJA',
            'alias' => 'Caja prueba',
            'moneda' => 'PEN',
            'estado' => 'ACTIVO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $documentId = DB::table('comprobantes')->insertGetId([
            'empresa_id' => $companyId,
            'tercero_id' => $provider->id,
            'operacion' => 'COMPRA',
            'naturaleza' => 'CARGO',
            'tipo_documento' => 'FACTURA',
            'codigo' => 'DOC-PRUEBA',
            'origen_codigo' => 'COMPRA',
            'origen_clave' => 'PRUEBA:LIMPIEZA',
            'fecha_emision' => today(),
            'moneda' => 'PEN',
            'subtotal' => 100,
            'impuesto' => 0,
            'total' => 100,
            'saldo_pendiente' => 100,
            'estado' => 'PENDIENTE',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('comprobante_detalles')->insert([
            'comprobante_id' => $documentId,
            'tipo_pollo_id' => $chickenTypeId,
            'descripcion' => 'Compra de prueba',
            'peso_neto_kg' => 10,
            'precio_kg' => 10,
            'subtotal' => 100,
            'created_at' => $now,
        ]);
        $productTicketId = DB::table('tickets_despacho_productos')->insertGetId([
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'referencia_externa' => (string) Str::uuid(),
            'codigo' => 'PD-PRUEBA-001',
            'fecha_operativa' => today(),
            'cliente_id' => $client->id,
            'tipo_cliente' => 'CLIENTE_REGISTRADO',
            'cliente_tipo_documento_snapshot' => $client->tipo_documento,
            'cliente_numero_documento_snapshot' => $client->numero_documento,
            'cliente_nombre_snapshot' => $client->nombre_razon_social,
            'moneda' => 'PEN',
            'cantidad_total' => 1,
            'peso_leido_total_kg' => 2,
            'merma_total_gramos' => 100,
            'peso_neto_total_kg' => 1.9,
            'subtotal' => 7.6,
            'total' => 7.6,
            'estado' => 'REGISTRADO',
            'registrado_at' => $now,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('pesadas_despacho_productos')->insert([
            'ticket_despacho_producto_id' => $productTicketId,
            'numero' => 1,
            'producto_despacho_id' => $dispatchProductId,
            'producto_nombre_snapshot' => 'Producto de prueba conservado',
            'modo_precio_snapshot' => 'POR_KG',
            'precio_catalogo_snapshot' => 4,
            'precio_venta_snapshot' => 4,
            'origen_precio' => 'CATALOGO',
            'cantidad' => 1,
            'origen_peso' => 'MANUAL',
            'peso_leido_kg' => 2,
            'merma_catalogo_gramos_unidad' => 100,
            'merma_total_gramos' => 100,
            'peso_neto_kg' => 1.9,
            'importe' => 7.6,
            'pesada_at' => $now,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('comprobante_tickets_despacho_productos')->insert([
            'comprobante_id' => $documentId,
            'ticket_despacho_producto_id' => $productTicketId,
            'importe_aplicado' => 7.6,
        ]);

        $paymentId = DB::table('pagos')->insertGetId([
            'empresa_id' => $companyId,
            'tercero_id' => $provider->id,
            'codigo' => 'PAG-PRUEBA',
            'tipo' => 'PAGO_PROVEEDOR',
            'proveedor_id' => $provider->id,
            'cuenta_origen_id' => $accountId,
            'direccion' => 'SALIDA',
            'fecha_hora' => $now,
            'metodo' => 'EFECTIVO',
            'moneda' => 'PEN',
            'importe' => 100,
            'estado' => 'REGISTRADO',
            'created_by' => $user->id,
            'created_at' => $now,
        ]);
        $collectorId = DB::table('cobradores')->insertGetId([
            'empresa_id' => $companyId,
            'nombre' => 'COBRADOR CONSERVADO',
            'estado' => 'ACTIVO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $collectionId = DB::table('cobranzas')->insertGetId([
            'empresa_id' => $companyId,
            'cobrador_id' => $collectorId,
            'cobrador_nombre_snapshot' => 'COBRADOR CONSERVADO',
            'codigo' => 'COB-PRUEBA',
            'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'cobranza-prueba'),
            'cuenta_destino_id' => $accountId,
            'metodo_pago_id' => DB::table('metodos_pago')->where('codigo', 'DEPOSITO')->value('id'),
            'fecha_hora' => $now,
            'referencia' => 'VOUCHER-PRUEBA',
            'moneda' => 'PEN',
            'importe_total' => 110,
            'estado' => 'REGISTRADO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('cobranza_detalles')->insert([
            'cobranza_id' => $collectionId,
            'pago_id' => $paymentId,
            'cliente_id' => $client->id,
            'fecha_recepcion' => today(),
            'medio_recepcion' => 'EFECTIVO',
            'importe' => 100,
            'orden' => 1,
            'created_at' => $now,
        ]);
        $pendingPaymentId = DB::table('pagos')->insertGetId([
            'empresa_id' => $companyId,
            'codigo' => 'PAG-PENDIENTE-PRUEBA',
            'tipo' => 'DEPOSITO_NO_ASIGNADO',
            'cuenta_destino_id' => $accountId,
            'metodo_pago_id' => DB::table('metodos_pago')->where('codigo', 'DEPOSITO')->value('id'),
            'direccion' => 'INGRESO',
            'fecha_hora' => $now,
            'metodo' => 'DEPOSITO',
            'referencia' => 'VOUCHER-PRUEBA',
            'moneda' => 'PEN',
            'importe' => 10,
            'estado' => 'REGISTRADO',
            'created_by' => $user->id,
            'created_at' => $now,
        ]);
        DB::table('cobranza_pendientes')->insert([
            'cobranza_id' => $collectionId,
            'pago_id' => $pendingPaymentId,
            'importe' => 10,
            'created_at' => $now,
        ]);
        $reversePaymentId = DB::table('pagos')->insertGetId([
            'empresa_id' => $companyId,
            'tercero_id' => $provider->id,
            'codigo' => 'REV-PRUEBA',
            'tipo' => 'REVERSA',
            'proveedor_id' => $provider->id,
            'cuenta_destino_id' => $accountId,
            'direccion' => 'ENTRADA',
            'fecha_hora' => $now,
            'metodo' => 'EFECTIVO',
            'moneda' => 'PEN',
            'importe' => 100,
            'estado' => 'REGISTRADO',
            'reversa_de_pago_id' => $paymentId,
            'created_by' => $user->id,
            'created_at' => $now,
        ]);
        $collectionAssignmentId = DB::table('cobranza_asignaciones')->insertGetId([
            'empresa_id' => $companyId,
            'cobranza_id' => $collectionId,
            'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'asignacion-cobranza-prueba'),
            'importe_pendiente_antes' => 10,
            'importe_asignado' => 10,
            'importe_pendiente_despues' => 0,
            'pago_pendiente_anterior_id' => $pendingPaymentId,
            'pago_reversa_id' => $reversePaymentId,
            'pago_pendiente_nuevo_id' => null,
            'created_by' => $user->id,
            'created_at' => $now,
        ]);
        DB::table('cobranza_detalles')
            ->where('cobranza_id', $collectionId)
            ->update(['asignacion_id' => $collectionAssignmentId]);
        DB::table('gastos_empresa')->insert([
            'empresa_id' => $companyId,
            'pago_id' => $paymentId,
            'codigo' => 'GAS-PRUEBA',
            'idempotency_key' => (string) Str::uuid(),
            'categoria' => 'OTRO',
            'concepto' => 'Gasto de prueba',
            'destino' => 'Destino de prueba',
            'estado' => 'REGISTRADO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('pagos_despacho_productos')->insert([
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'pago_id' => $paymentId,
            'idempotency_key' => (string) Str::uuid(),
            'request_hash' => hash('sha256', 'pago-productos-prueba'),
            'estado' => 'REGISTRADO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach (['PRIOR_DEBT', 'CREDIT'] as $adjustmentType) {
            DB::table('ajustes_despacho_productos')->insert([
                'empresa_id' => $companyId,
                'sucursal_id' => $branchId,
                'tipo' => $adjustmentType,
                'comprobante_id' => $adjustmentType === 'PRIOR_DEBT' ? $documentId : null,
                'pago_id' => $adjustmentType === 'CREDIT' ? $paymentId : null,
                'idempotency_key' => (string) Str::uuid(),
                'request_hash' => hash('sha256', 'cleanup-adjustment-'.$adjustmentType),
                'fecha_hora' => $now,
                'estado' => 'REGISTRADO',
                'created_by' => $user->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        DB::table('movimientos_caja_efectivo')->insert([
            'empresa_id' => $companyId,
            'pago_id' => $paymentId,
            'codigo' => 'CAJ-PRUEBA',
            'idempotency_key' => (string) Str::uuid(),
            'caja_id' => $accountId,
            'direccion' => 'EGRESO',
            'contraparte_tipo' => 'OTRO',
            'detalle' => 'Movimiento de caja de prueba',
            'estado' => 'REGISTRADO',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('pago_aplicaciones')->insert([
            'pago_id' => $paymentId,
            'comprobante_id' => $documentId,
            'lado' => 'CXP',
            'importe_aplicado' => 100,
            'created_by' => $user->id,
            'created_at' => $now,
        ]);
        DB::table('pago_aplicacion_operaciones')->insert([
            'empresa_id' => $companyId,
            'pago_id' => $paymentId,
            'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'aplicacion-prueba'),
            'importe_total' => 100,
            'aplicaciones' => json_encode([[
                'comprobante_id' => $documentId,
                'importe_aplicado' => '100.00',
            ]], JSON_THROW_ON_ERROR),
            'observaciones' => 'Aplicación de prueba para limpieza',
            'created_by' => $user->id,
            'created_at' => $now,
        ]);
        DB::table('ticket_precio_ajuste_operaciones')->insert([
            'empresa_id' => $companyId,
            'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'ajuste-ticket-prueba'),
            'resultado' => json_encode([
                'matched_tickets' => 1,
                'updated_tickets' => 1,
                'updated_prices' => 1,
                'tickets_without_type' => 0,
            ], JSON_THROW_ON_ERROR),
            'created_by' => $user->id,
            'created_at' => $now,
        ]);

        $purchaseId = DB::table('compras')->insertGetId([
            'empresa_id' => $companyId,
            'proveedor_id' => $provider->id,
            'comprobante_id' => $documentId,
            'pago_inicial_id' => $paymentId,
            'codigo' => 'COM-PRUEBA',
            'idempotency_key' => (string) Str::uuid(),
            'tipo_documento' => 'FACTURA',
            'numero_documento' => 'F-PRUEBA',
            'numero_documento_activo' => 'F-PRUEBA',
            'fecha_compra' => today(),
            'condicion' => 'CONTADO',
            'moneda' => 'PEN',
            'subtotal' => 100,
            'impuesto' => 0,
            'total' => 100,
            'estado' => 'REGISTRADA',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('compra_detalles')->insert([
            'compra_id' => $purchaseId,
            'tipo_pollo_id' => $chickenTypeId,
            'descripcion' => 'Detalle de prueba',
            'peso_kg' => 10,
            'precio_kg' => 10,
            'subtotal' => 100,
            'created_at' => $now,
        ]);

        $scheduleId = DB::table('programaciones_recepcion')->insertGetId([
            'sucursal_id' => $branchId,
            'fecha_operativa' => today(),
            'estado' => 'PUBLICADA',
            'publicada_por' => $user->id,
            'publicada_at' => $now,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('programacion_recepcion_almacenes')->insert([
            'programacion_id' => $scheduleId,
            'almacen_id' => $warehouseId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $scheduleDetailId = DB::table('programacion_recepcion_detalles')->insertGetId([
            'programacion_id' => $scheduleId,
            'proveedor_vehiculo_id' => $assignmentId,
            'conductor_id' => $driver->id,
            'conductor_nombre_snapshot' => $driver->nombre_completo,
            'numero_visita' => 1,
            'estado' => 'PENDIENTE',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $journeyId = DB::table('jornadas_operativas')->insertGetId([
            'sucursal_id' => $branchId,
            'fecha_operativa' => today(),
            'estado' => 'ABIERTA',
            'abierta_por' => $user->id,
            'inicio_at' => $now,
            'cierre_programado_at' => $now->copy()->addDay(),
        ]);
        $liveReceptionId = DB::table('recepciones_pollo_vivo')->insertGetId([
            'jornada_id' => $journeyId,
            'origen' => 'Camión del día',
            'estado' => 'ABIERTA',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $ticketId = DB::table('tickets_despacho')->insertGetId([
            'jornada_id' => $journeyId,
            'codigo' => 'TCK-PRUEBA',
            'referencia_externa' => (string) Str::uuid(),
            'canal' => 'MAYORISTA',
            'tipo_operacion' => 'DESPACHO',
            'cliente_destino_id' => $client->id,
            'vehiculo_entrega_id' => $truck->id,
            'conductor_entrega_id' => $driver->id,
            'estado' => 'CERRADO',
            'cerrado_por' => $user->id,
            'cerrado_at' => $now,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('ticket_precios')->insert([
            'ticket_id' => $ticketId,
            'tipo_pollo_id' => $chickenTypeId,
            'precio_historial_id' => $currentPriceId,
            'precio_kg' => 9,
            'origen_precio' => 'PROVEEDOR',
            'congelado_por' => $user->id,
            'created_at' => $now,
        ]);
        $scaleReadingId = DB::table('lecturas_balanza')->insertGetId([
            'balanza_id' => $scaleId,
            'peso_kg' => 32,
            'trama_cruda' => '32.000',
            'modo_conexion' => 'SERIAL',
            'capturada_at' => $now,
            'capturada_por' => $user->id,
        ]);
        $liveScaleReadingId = DB::table('lecturas_balanza')->insertGetId([
            'balanza_id' => $scaleId,
            'peso_kg' => 35,
            'trama_cruda' => '35.000',
            'modo_conexion' => 'SERIAL',
            'capturada_at' => $now,
            'capturada_por' => $user->id,
        ]);
        $weighingId = DB::table('pesadas')->insertGetId([
            'ticket_id' => $ticketId,
            'numero' => 1,
            'tipo_pollo_id' => $chickenTypeId,
            'tipo_java_id' => $cageTypeId,
            'lectura_balanza_id' => $scaleReadingId,
            'condicion_pollo' => 'VIVO',
            'sexo' => 'MACHO',
            'proveedor_origen_id' => $provider->id,
            'vehiculo_id' => $truck->id,
            'programacion_recepcion_detalle_id' => $scheduleDetailId,
            'placa_snapshot' => $truck->placa,
            'origen_peso' => 'BALANZA',
            'aves_por_java' => 10,
            'cantidad_javas' => 1,
            'cantidad_aves' => 10,
            'peso_java_kg_snapshot' => 7,
            'peso_leido_kg' => 32,
            'peso_bruto_kg' => 32,
            'tara_total_kg' => 7,
            'peso_neto_kg' => 25,
            'pesada_at' => $now,
            'estado' => 'ACTIVA',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('pesadas_recepcion_pollo_vivo')->insert([
            'recepcion_id' => $liveReceptionId,
            'idempotency_key' => (string) Str::uuid(),
            'numero' => 1,
            'columna' => 1,
            'propietario_tipo' => 'EXTERNA',
            'propietario_externo_id' => $provider->id,
            'destino_tipo' => 'ALMACEN',
            'almacen_destino_id' => $warehouseId,
            'sexo' => 'MACHO',
            'tipo_pollo_id' => $chickenTypeId,
            'tipo_java_id' => $cageTypeId,
            'lectura_balanza_id' => $liveScaleReadingId,
            'origen_peso' => 'BALANZA_RECEPCION_POLLO_VIVO',
            'aves_por_java' => 10,
            'cantidad_javas' => 1,
            'cantidad_aves' => 10,
            'peso_java_kg_snapshot' => 7,
            'peso_leido_kg' => 35,
            'peso_bruto_kg' => 35,
            'tara_total_kg' => 7,
            'peso_neto_kg' => 28,
            'pesada_at' => $now,
            'estado' => 'ACTIVA',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('comprobante_tickets')->insert([
            'comprobante_id' => $documentId,
            'ticket_id' => $ticketId,
            'importe_aplicado' => 100,
        ]);
        DB::table('comprobante_pesadas')->insert([
            'comprobante_id' => $documentId,
            'pesada_id' => $weighingId,
            'importe_aplicado' => 100,
        ]);
        DB::table('costos_compra_pesadas')->insert([
            'pesada_id' => $weighingId,
            'proveedor_id' => $provider->id,
            'precio_historial_id' => $currentPriceId,
            'precio_kg' => 9,
            'peso_kg' => 25,
            'importe' => 225,
            'estado' => 'ACTIVO',
            'origen' => 'MANUAL',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $inventoryMovementId = DB::table('movimientos_inventario')->insertGetId([
            'sucursal_id' => $branchId,
            'ticket_id' => $ticketId,
            'tipo' => 'ENTRADA',
            'almacen_destino_id' => $warehouseId,
            'tercero_origen_id' => $provider->id,
            'estado' => 'CONFIRMADO',
            'fecha_hora' => $now,
            'confirmado_por' => $user->id,
            'confirmado_at' => $now,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('recepcion_pollo_vivo_tickets')->insert([
            'recepcion_id' => $liveReceptionId,
            'ticket_despacho_id' => $ticketId,
            'movimiento_inventario_id' => $inventoryMovementId,
            'columna' => 5,
            'request_hash' => hash('sha256', 'cleanup-fixture'),
            'cantidad_javas_aplicada' => 1,
            'revision' => 1,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('movimiento_detalles')->insert([
            'movimiento_id' => $inventoryMovementId,
            'pesada_id' => $weighingId,
            'tipo_pollo_id' => $chickenTypeId,
            'cantidad_aves' => 10,
            'peso_neto_kg' => 25,
            'created_at' => $now,
        ]);
        DB::table('existencias_almacen')->insert([
            'almacen_id' => $warehouseId,
            'tipo_pollo_id' => $chickenTypeId,
            'cantidad_aves' => 10,
            'peso_neto_kg' => 25,
            'updated_at' => $now,
        ]);
        DB::table('movimientos_javas')->insert([
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'jornada_id' => $journeyId,
            'cliente_id' => $client->id,
            'tipo' => 'DESPACHO',
            'cantidad' => 1,
            'cantidad_bandejas' => 0,
            'ticket_despacho_id' => $ticketId,
            'vehiculo_id' => $truck->id,
            'conductor_id' => $driver->id,
            'fecha_movimiento' => $now,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('ajustes_saldos_javas')->insert([
            'empresa_id' => $companyId,
            'sucursal_id' => $branchId,
            'jornada_id' => $journeyId,
            'cliente_id' => $client->id,
            'saldo_anterior_javas' => 1,
            'saldo_nuevo_javas' => 2,
            'diferencia_javas' => 1,
            'saldo_anterior_bandejas' => 0,
            'saldo_nuevo_bandejas' => 0,
            'diferencia_bandejas' => 0,
            'motivo' => 'Corrección de prueba para limpieza.',
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('inventarios_javas')->insert([
            'empresa_id' => $companyId,
            'cantidad_total' => 100,
            'cantidad_total_bandejas' => 50,
            'updated_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $dailyJavaCountId = DB::table('conteos_diarios_javas')->insertGetId([
            'empresa_id' => $companyId,
            'jornada_id' => $journeyId,
            'cantidad_en_empresa' => 99,
            'cantidad_en_empresa_bandejas' => 50,
            'cantidad_esperada' => 99,
            'cantidad_esperada_bandejas' => 50,
            'diferencia' => 0,
            'diferencia_bandejas' => 0,
            'contado_at' => $now,
            'contado_por' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('conteos_diarios_javas_camiones')->insert([
            'conteo_diario_java_id' => $dailyJavaCountId,
            'vehiculo_id' => $truck->id,
            'placa_snapshot' => $truck->placa,
            'cantidad_javas' => 0,
            'cantidad_bandejas' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('auditoria_eventos')->insert([
            'empresa_id' => $companyId,
            'usuario_id' => $user->id,
            'entidad' => 'PRUEBA',
            'entidad_id' => '1',
            'accion' => 'CREAR',
            'created_at' => $now,
        ]);
        DB::table('personal_access_tokens')->insert([
            'tokenable_type' => User::class,
            'tokenable_id' => $user->id,
            'name' => 'token-prueba',
            'token' => hash('sha256', 'token-prueba'),
            'abilities' => '["api"]',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('sessions')->insert([
            'id' => 'sesion-prueba',
            'user_id' => $user->id,
            'payload' => 'datos-prueba',
            'last_activity' => $now->timestamp,
        ]);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => 'token-restablecimiento-prueba',
            'created_at' => $now,
        ]);
        DB::table('cache')->insert([
            'key' => 'saldo-prueba',
            'value' => '100.00',
            'expiration' => $now->copy()->addHour()->timestamp,
        ]);
        DB::table('cache_locks')->insert([
            'key' => 'limpieza-prueba',
            'owner' => 'test',
            'expiration' => $now->copy()->addHour()->timestamp,
        ]);
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'available_at' => $now->timestamp,
            'created_at' => $now->timestamp,
        ]);
        DB::table('job_batches')->insert([
            'id' => 'lote-prueba',
            'name' => 'Lote de prueba',
            'total_jobs' => 1,
            'pending_jobs' => 1,
            'failed_jobs' => 0,
            'failed_job_ids' => '[]',
            'created_at' => $now->timestamp,
        ]);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{}',
            'exception' => 'Excepción de prueba',
            'failed_at' => $now,
        ]);

        $this->createReceptionSyncScenario(
            $user,
            $branchId,
            $client->id,
            $documentId,
            $currentPriceId,
            $chickenTypeId,
        );

        return [
            'user_id' => $user->id,
            'company_id' => $companyId,
            'financial_entity_id' => $entityId,
            'financial_account_id' => $accountId,
            'collector_id' => $collectorId,
            'client_id' => $client->id,
            'provider_id' => $provider->id,
            'driver_id' => $driver->id,
            'truck_id' => $truck->id,
            'assignment_id' => $assignmentId,
            'chicken_type_id' => $chickenTypeId,
        ];
    }

    private function createReceptionSyncScenario(
        User $user,
        int $branchId,
        int $clientId,
        int $documentId,
        int $priceHistoryId,
        int $chickenTypeId,
    ): void {
        $now = now();
        $deviceId = (string) Str::uuid();
        $recordUuid = (string) Str::uuid();
        $snapshotId = (string) Str::uuid();

        DB::table('reception_sync_tokens')->insert([
            'empresa_id' => $user->empresa_id,
            'sucursal_id' => $branchId,
            'user_id' => $user->id,
            'device_id' => $deviceId,
            'device_name' => 'Balanza de prueba',
            'token_prefix' => 'rpv_prueba',
            'token_hash' => hash('sha256', 'sync-cleanup-test'),
            'password_fingerprint' => hash('sha256', $user->password_hash),
            'expires_at' => $now->copy()->addDay(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $recordId = DB::table('reception_sync_records')->insertGetId([
            'company_id' => $user->empresa_id,
            'branch_id' => $branchId,
            'device_id' => $deviceId,
            'uuid' => $recordUuid,
            'kind' => 'ticket',
            'operating_date' => today(),
            'payload' => json_encode(['uuid' => $recordUuid], JSON_THROW_ON_ERROR),
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('reception_sync_weighing_keys')->insert([
            'branch_id' => $branchId,
            'record_id' => $recordId,
            'uuid' => (string) Str::uuid(),
        ]);
        DB::table('reception_sync_operations')->insert([
            'company_id' => $user->empresa_id,
            'branch_id' => $branchId,
            'device_id' => $deviceId,
            'operation_id' => (string) Str::uuid(),
            'entity_id' => $recordUuid,
            'request_hash' => hash('sha256', 'sync-cleanup-request'),
            'request' => json_encode(['entity_id' => $recordUuid], JSON_THROW_ON_ERROR),
            'result' => json_encode(['status' => 'applied'], JSON_THROW_ON_ERROR),
            'actor_id' => $user->id,
            'created_at' => $now,
        ]);
        DB::table('reception_sync_financial_links')->insert([
            'record_id' => $recordId,
            'document_id' => $documentId,
            'price_history_id' => $priceHistoryId,
            'chicken_type_id' => $chickenTypeId,
            'client_id' => $clientId,
            'price_kg' => 9,
            'price_source' => 'CLIENTE',
            'priced_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('reception_sync_snapshots')->insert([
            'id' => $snapshotId,
            'company_id' => $user->empresa_id,
            'branch_id' => $branchId,
            'device_id' => $deviceId,
            'total_items' => 1,
            'created_at' => $now,
            'expires_at' => $now->copy()->addDay(),
        ]);
        DB::table('reception_sync_snapshot_items')->insert([
            'snapshot_id' => $snapshotId,
            'sequence' => 1,
            'entity' => 'record',
            'entity_key' => 'offline:'.$recordUuid,
            'data' => json_encode(['uuid' => $recordUuid], JSON_THROW_ON_ERROR),
        ]);
    }
}
