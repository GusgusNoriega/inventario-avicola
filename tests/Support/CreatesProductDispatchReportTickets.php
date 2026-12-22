<?php

namespace Tests\Support;

use App\Models\ProductoDespacho;
use App\Models\TicketDespachoProducto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CreatesProductDispatchReportTickets
{
    private int $ticketSequence = 0;

    private function createBranch(int $companyId): int
    {
        return (int) DB::table('sucursales')->insertGetId([
            'empresa_id' => $companyId,
            'codigo' => 'RG-'.Str::random(8),
            'nombre' => 'Sucursal reporte general',
            'zona_horaria' => 'America/Lima',
            'estado' => 'ACTIVO',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createProduct(string $name): int
    {
        return (int) DB::table('productos_despacho')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'nombre' => $name,
            'nombre_normalizado' => mb_strtolower($name),
            'modo_precio' => ProductoDespacho::PRICE_MODE_KG,
            'precio_venta' => '12.0000',
            'merma_gramos_unidad' => 0,
            'estado' => ProductoDespacho::STATUS_ACTIVE,
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createVariation(string $name, ?int $productId = null): int
    {
        return (int) DB::table('variaciones_producto_despacho')->insertGetId([
            'producto_despacho_id' => $productId ?? $this->productId,
            'nombre' => $name,
            'nombre_normalizado' => mb_strtolower($name),
            'modo_precio' => ProductoDespacho::PRICE_MODE_KG,
            'precio_venta' => '12.0000',
            'merma_gramos_unidad' => 0,
            'orden' => 1,
            'estado' => 'ACTIVO',
            'created_by' => $this->user->id,
            'updated_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param list<array<string, mixed>> $lines */
    private function createTicket(string $registeredAt, array $lines, array $attributes = []): int
    {
        $sequence = ++$this->ticketSequence;
        $ticketId = (int) DB::table('tickets_despacho_productos')->insertGetId([
            'empresa_id' => $this->user->empresa_id,
            'sucursal_id' => $this->branchId,
            'referencia_externa' => (string) Str::uuid(),
            'numero_lista' => $sequence,
            'codigo' => 'RG-'.$sequence,
            'titulo_ticket_snapshot' => 'CONTROL DE DESPACHO',
            'fecha_operativa' => substr($registeredAt, 0, 10),
            'tipo_cliente' => TicketDespachoProducto::CUSTOMER_PUBLIC,
            'cliente_nombre_snapshot' => TicketDespachoProducto::PUBLIC_SALE_LABEL,
            'moneda' => 'PEN',
            'cantidad_total' => 0,
            'peso_leido_total_kg' => '0.000',
            'merma_total_gramos' => 0,
            'tara_total_gramos' => 0,
            'peso_neto_total_kg' => '0.000',
            'subtotal' => '0.00',
            'total' => '0.00',
            'estado' => TicketDespachoProducto::STATUS_REGISTERED,
            'registrado_at' => $registeredAt,
            'created_by' => $this->user->id,
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);
        foreach ($lines as $index => $line) {
            DB::table('pesadas_despacho_productos')->insert([
                'ticket_despacho_producto_id' => $ticketId,
                'numero' => $index + 1,
                'producto_despacho_id' => $line['product_id'] ?? $this->productId,
                'variacion_producto_despacho_id' => $line['variation_id'] ?? null,
                'producto_nombre_snapshot' => $line['name'] ?? 'Pavo',
                'variacion_nombre_snapshot' => array_key_exists('variation', $line) ? $line['variation'] : (isset($line['variation_id']) ? 'Variación histórica' : null),
                'modo_precio_snapshot' => ProductoDespacho::PRICE_MODE_KG,
                'precio_catalogo_snapshot' => '12.0000',
                'precio_venta_snapshot' => '12.0000',
                'origen_precio' => 'CATALOGO',
                'cantidad' => $line['quantity'] ?? 1,
                'origen_peso' => 'MANUAL',
                'peso_leido_kg' => $line['read'] ?? '1.000',
                'merma_catalogo_gramos_unidad' => 0,
                'merma_aplicada_gramos_unidad' => 0,
                'merma_total_gramos' => $line['waste'] ?? 0,
                'tara_gramos' => $line['tare'] ?? 0,
                'peso_neto_kg' => $line['net'] ?? '1.000',
                'importe' => $line['amount'] ?? '12.00',
                'pesada_at' => $registeredAt,
                'created_by' => $attributes['created_by'] ?? $this->user->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $ticketId;
    }
}
