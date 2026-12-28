<?php

namespace App\Services;

use App\Models\Balanza;
use App\Models\Pesada;
use App\Models\TicketDespacho;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final class FinancialTicketFilters
{
    public const MODULES = [
        'MINORISTA_1' => 'Despacho minorista 1',
        'MINORISTA_2' => 'Despacho minorista 2',
        'MAYORISTA_1' => 'Despacho mayorista 1',
        'MAYORISTA_2' => 'Despacho mayorista 2',
        'RECEPCION_POLLO_VIVO' => 'Recepción de pollo vivo',
    ];

    public const SALE_TYPES = [
        'PUBLICO' => 'Venta al público',
        'SIN_CLIENTE' => 'Sin cliente asignado',
        'CON_CLIENTE' => 'Con cliente registrado',
    ];

    /** @param Builder<TicketDespacho> $query */
    public static function apply(Builder $query, int $companyId, array $filters): void
    {
        $module = $filters['modulo'] ?? null;
        if (in_array($module, ['MINORISTA_1', 'MINORISTA_2'], true)) {
            $query->where('tickets_despacho.canal', TicketDespacho::CHANNEL_RETAIL)
                ->where(self::retailStation($companyId), '=', $module === 'MINORISTA_2' ? 2 : 1);
        } elseif ($module !== null) {
            $query->where('tickets_despacho.canal', TicketDespacho::CHANNEL_WHOLESALE)
                ->where('tickets_despacho.modulo_origen', match ($module) {
                    'MAYORISTA_1' => null,
                    'MAYORISTA_2' => TicketDespacho::SOURCE_WHOLESALE_TWO,
                    'RECEPCION_POLLO_VIVO' => TicketDespacho::SOURCE_LIVE_CHICKEN_RECEPTION,
                });
        }

        if (isset($filters['producto_id'])) {
            $query->whereExists(self::weighings($companyId)
                ->where('w.tipo_pollo_id', (int) $filters['producto_id'])->selectRaw('1'));
        }

        $sale = $filters['tipo_venta'] ?? null;
        if ($sale === 'CON_CLIENTE') {
            $query->whereNotNull('tickets_despacho.cliente_destino_id');
        } elseif ($sale === 'PUBLICO' || $sale === 'SIN_CLIENTE') {
            // La ficha se identifica en el catálogo de la empresa. No se reasignan cuentas ni cobros.
            $publicIds = $sale === 'PUBLICO'
                ? DB::table('terceros')->where('empresa_id', $companyId)
                    ->pluck('nombre_razon_social', 'id')->filter(RetailPublicSale::isPublicName(...))->keys()->all()
                : [];
            $query->where(function (Builder $saleQuery) use ($publicIds): void {
                $saleQuery->where(fn (Builder $anonymous) => $anonymous
                    ->where('tickets_despacho.canal', TicketDespacho::CHANNEL_RETAIL)
                    ->whereNull('tickets_despacho.cliente_destino_id'));
                if ($publicIds) {
                    $saleQuery->orWhereIn('tickets_despacho.cliente_destino_id', $publicIds);
                }
            });
        }
    }

    public static function isPublicSale(TicketDespacho $ticket): bool
    {
        return $ticket->cliente_destino_id === null
            ? $ticket->canal === TicketDespacho::CHANNEL_RETAIL
            : RetailPublicSale::isPublicName($ticket->clienteDestino?->nombre_razon_social);
    }

    public static function moduleLabel(TicketDespacho $ticket): string
    {
        if ($ticket->canal === TicketDespacho::CHANNEL_RETAIL) {
            return self::MODULES['MINORISTA_'.$ticket->retail_station] ?? 'Minorista sin identificar';
        }

        return match ($ticket->modulo_origen) {
            null => self::MODULES['MAYORISTA_1'],
            TicketDespacho::SOURCE_WHOLESALE_TWO => self::MODULES['MAYORISTA_2'],
            TicketDespacho::SOURCE_LIVE_CHICKEN_RECEPTION => self::MODULES['RECEPCION_POLLO_VIVO'],
            default => 'Módulo sin identificar',
        };
    }

    /** Como resolvedRetailStation(), considera todas las pesadas antes de filtrar por producto. */
    public static function retailStation(int $companyId): QueryBuilder
    {
        return self::weighings($companyId)
            ->leftJoin('ajustes_peso_minorista as a', fn ($join) => $join
                ->on('a.id', '=', 'w.ajuste_peso_minorista_id')->whereIn('a.estacion', [1, 2]))
            ->selectRaw('CASE
                WHEN COUNT(DISTINCT CASE WHEN w.origen_peso IN (?, ?) THEN w.origen_peso END) > 1 THEN NULL
                WHEN MAX(CASE WHEN w.origen_peso = ? THEN 1 ELSE 0 END) = 1 THEN 1
                WHEN MAX(CASE WHEN w.origen_peso = ? THEN 1 ELSE 0 END) = 1 THEN 2
                WHEN COUNT(DISTINCT a.estacion) > 1 THEN NULL
                ELSE COALESCE(MAX(a.estacion), 1) END', [
                Balanza::CODE_RETAIL_1, Balanza::CODE_RETAIL_2, Balanza::CODE_RETAIL_1, Balanza::CODE_RETAIL_2,
            ]);
    }

    /** Solo pesadas vigentes o anuladas junto con el ticket en el ciclo actual. */
    private static function weighings(int $companyId): QueryBuilder
    {
        return DB::table('pesadas as w')
            ->whereColumn('w.ticket_id', 'tickets_despacho.id')
            ->where(fn ($records) => $records->where('w.estado', Pesada::STATUS_ACTIVE)
                ->orWhere(fn ($voided) => $voided
                    ->where('tickets_despacho.estado', TicketDespacho::STATUS_VOIDED)
                    ->where('w.estado', Pesada::STATUS_VOIDED)
                    ->whereColumn('w.anulada_at', 'tickets_despacho.anulado_at')
                    ->whereColumn('w.anulada_por', 'tickets_despacho.anulado_por')
                    ->whereExists(fn ($audit) => $audit->selectRaw('1')->from('auditoria_eventos as ev')
                        ->where('ev.empresa_id', $companyId)
                        ->where('ev.entidad', 'pesadas')->where('ev.accion', 'ANULAR_POR_TICKET')
                        ->whereRaw('ev.entidad_id = CAST(w.id AS CHAR)')
                        ->where('ev.datos_antes->estado', Pesada::STATUS_ACTIVE)
                        ->whereColumn('ev.datos_antes->ticket_id', 'w.ticket_id')
                        ->whereColumn('ev.datos_despues->ticket_id', 'w.ticket_id')
                        ->whereColumn('ev.datos_despues->estado', 'w.estado')
                        ->whereColumn('ev.datos_despues->anulada_at', 'w.anulada_at')
                        ->whereColumn('ev.datos_despues->anulada_por', 'w.anulada_por')
                        ->whereColumn('ev.datos_despues->motivo_anulacion', 'w.motivo_anulacion'))));
    }
}
