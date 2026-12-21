<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DevelopmentDataCleanupSeeder extends Seeder
{
    /**
     * Tables are ordered from children to parents so the cleanup remains
     * compatible with MySQL and SQLite without disabling foreign keys.
     *
     * @var list<string>
     */
    public const TABLES_TO_CLEAN = [
        'reception_sync_financial_links',
        'reception_sync_weighing_keys',
        'reception_sync_operations',
        'reception_sync_records',
        'reception_sync_snapshot_items',
        'reception_sync_snapshots',
        'reception_sync_tokens',
        'compra_detalles',
        'compras',
        'cobranza_pendientes',
        'cobranza_detalles',
        'cobranza_asignaciones',
        'cobranzas',
        'pago_aplicacion_operaciones',
        'ticket_precio_ajuste_operaciones',
        'pago_aplicaciones',
        'movimientos_caja_efectivo',
        'gastos_empresa',
        'pagos_despacho_productos',
        'ajustes_despacho_productos',
        'pagos',
        'comprobante_tickets_despacho_productos',
        'comprobante_tickets',
        'comprobante_pesadas',
        'comprobante_detalles',
        'comprobantes',
        'costos_compra_pesadas',
        'recepcion_pollo_vivo_tickets',
        'movimiento_detalles',
        'movimientos_inventario',
        'ajustes_saldos_javas',
        'movimientos_javas',
        'conteos_diarios_javas_camiones',
        'conteos_diarios_javas',
        'inventarios_javas',
        'existencias_almacen',
        'ticket_precios',
        'pesadas_despacho_productos',
        'pesadas',
        'pesadas_recepcion_pollo_vivo',
        'lecturas_balanza',
        'tickets_despacho_productos',
        'tickets_despacho',
        'programacion_recepcion_almacenes',
        'programacion_recepcion_detalles',
        'programaciones_recepcion',
        'recepciones_pollo_vivo',
        'jornadas_operativas',
        'precios_historial',
        'listas_precios',
        'auditoria_eventos',
        'personal_access_tokens',
        'sessions',
        'password_reset_tokens',
        'cache_locks',
        'cache',
        'failed_jobs',
        'job_batches',
        'jobs',
    ];

    /**
     * Explicit inventory of tables that are intentionally not modified.
     * It includes the requested master data and the minimum infrastructure
     * required to keep the application usable after the cleanup.
     *
     * @var list<string>
     */
    public const PRESERVED_TABLES = [
        'migrations',
        'empresas',
        'sucursales',
        'usuarios',
        'roles',
        'permisos',
        'modulos_sistema',
        'usuario_roles',
        'rol_permisos',
        'rol_precios_mayorista',
        'terceros',
        'tercero_roles',
        'almacenes',
        'tipos_pollo',
        'tipos_java',
        'balanzas',
        'conductores',
        'vehiculos',
        'proveedor_vehiculos',
        'tipos_bandeja',
        'productos_despacho',
        'variaciones_producto_despacho',
        'ajustes_peso_minorista',
        'ajustes_peso_mayorista_2',
        'configuraciones_despacho_minorista',
        'configuraciones_despacho_productos',
        'configuraciones_recepcion_pollo_vivo',
        'logos_ticket',
        'metodos_pago',
        'entidades_financieras',
        'cuentas_financieras',
        'cobradores',
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'La limpieza de datos de prueba solo puede ejecutarse en los entornos local o testing.'
            );
        }

        if (app()->environment('local')
            && $this->command
            && ! $this->command->confirm(
                'Se eliminarán compras, pagos, despachos, pesadas, jornadas, inventarios, precios, registros y descargas de sincronización, tokens de dispositivos, sesiones, caché y colas. Se conservarán empresas, cuentas financieras y usuarios. ¿Deseas continuar?',
                false
            )) {
            $this->command->warn('Limpieza cancelada. No se modificó ningún registro.');

            return;
        }

        $deletedByTable = DB::transaction(function (): array {
            // Both columns have self-referencing RESTRICT foreign keys.
            DB::table('pagos')->update(['reversa_de_pago_id' => null]);
            DB::table('precios_historial')->update(['reemplaza_precio_id' => null]);

            $deleted = [];
            foreach (self::TABLES_TO_CLEAN as $table) {
                $deleted[$table] = DB::table($table)->delete();
            }

            return $deleted;
        }, 3);

        $this->command?->info(sprintf(
            'Limpieza finalizada: %d registros de prueba eliminados.',
            array_sum($deletedByTable)
        ));
        $this->command?->line(
            'Se conservaron empresas, cuentas financieras, usuarios, clientes, proveedores, camiones, choferes, asignaciones y configuración técnica.'
        );
    }
}
