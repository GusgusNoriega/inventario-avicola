<?php

namespace App\Services;

use App\Models\Pesada;
use App\Models\TicketDespacho;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class WholesaleDispatchReportService
{
    private const PAGE_SIZE = 40;

    public function report(User $user, object $branch, array $filters, bool $export = false): array
    {
        $now = CarbonImmutable::now($branch->zona_horaria);
        $cutoff = $user->empresa->hora_corte_operativo ?: '21:00:00';
        $today = $now->gte($now->setTimeFromTimeString($cutoff)) ? $now->addDay() : $now;
        $from = $filters['desde'] ?? $filters['hasta'] ?? $today->toDateString();
        $to = $filters['hasta'] ?? $from;
        $allowed = WholesalePriceAccess::allowed($user);

        $tickets = DB::table('tickets_despacho as t')
            ->join('jornadas_operativas as j', 'j.id', '=', 't.jornada_id')
            ->where('j.sucursal_id', $branch->id)
            ->where('j.fecha_operativa', '>=', $from)
            ->where('j.fecha_operativa', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->where('t.canal', TicketDespacho::CHANNEL_WHOLESALE)
            ->whereNull('t.modulo_origen')
            ->where('t.tipo_operacion', TicketDespacho::OPERATION_DISPATCH)
            ->where('t.estado', TicketDespacho::STATUS_CLOSED)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('pesadas as active')
                ->whereColumn('active.ticket_id', 't.id')->where('active.estado', Pesada::STATUS_ACTIVE));

        // Los precios restringidos quedan fuera tanto del detalle como de las sumas.
        $rows = (clone $tickets)
            ->join('pesadas as p', 'p.ticket_id', '=', 't.id')
            ->where('p.estado', Pesada::STATUS_ACTIVE)
            ->leftJoin('ticket_precios as tp', function (JoinClause $join) use ($allowed): void {
                $join->on('tp.ticket_id', '=', 'p.ticket_id')
                    ->on('tp.tipo_pollo_id', '=', 'p.tipo_pollo_id')
                    ->whereNotNull('t.cliente_destino_id')
                    ->whereIn('tp.tipo_pollo_id', $allowed->keys());
            });

        // Finanzas redondea el importe de cada pesada antes de sumar el producto.
        $totals = 'COUNT(*) as weighings, SUM(p.cantidad_aves) as birds, SUM(p.peso_neto_kg) as kg,
            SUM(ROUND(p.peso_neto_kg * tp.precio_kg, 2)) as amount';
        $summary = (clone $rows)->selectRaw("COUNT(DISTINCT t.id) as tickets, $totals")->first();
        $pages = max(1, (int) ceil($summary->tickets / self::PAGE_SIZE));
        $page = min((int) ($filters['page'] ?? 1), $pages);
        if (! $export) {
            $ids = $tickets->orderByDesc('j.fecha_operativa')->orderByDesc('t.cerrado_at')
                ->orderByDesc('t.id')->forPage($page, self::PAGE_SIZE)->pluck('t.id');
            $rows->whereIn('t.id', $ids);
        }

        $fields = [
            't.id', 't.codigo', 'j.fecha_operativa', 't.cerrado_at',
            'c.nombre_razon_social', 'a.nombre', 'tipo.id', 'tipo.nombre', 'tp.precio_kg',
        ];
        $products = $rows
            ->join('tipos_pollo as tipo', 'tipo.id', '=', 'p.tipo_pollo_id')
            ->leftJoin('terceros as c', 'c.id', '=', 't.cliente_destino_id')
            ->leftJoin('almacenes as a', 'a.id', '=', 't.almacen_destino_id')
            ->select('t.id', 't.codigo', 'j.fecha_operativa', 'c.nombre_razon_social as client',
                'a.nombre as warehouse', 'tipo.nombre as product', 'tp.precio_kg as price')
            ->selectRaw($totals)
            ->groupBy($fields)
            ->orderByDesc('j.fecha_operativa')->orderByDesc('t.cerrado_at')->orderByDesc('t.id')
            ->orderByRaw('MIN(p.numero)')
            ->cursor();

        $details = [];
        foreach ($products as $row) {
            $details[$row->id] ??= [
                'date' => $row->fecha_operativa,
                'code' => $row->codigo,
                'destination' => $row->client ?? $row->warehouse ?? 'Sin destino',
                'products' => [],
                'amount' => null,
                'partial' => false,
            ];
            $details[$row->id]['products'][] = [
                'name' => $row->product,
                'weighings' => $row->weighings,
                'birds' => $row->birds,
                'kg' => $row->kg,
                'price' => $row->price,
                'amount' => $row->amount,
            ];
            if ($row->amount === null) {
                $details[$row->id]['partial'] = true;
            } else {
                $details[$row->id]['amount'] = bcadd($details[$row->id]['amount'] ?? '0', (string) $row->amount, 2);
            }
        }

        return [
            'section' => 'wholesale_tickets',
            'branch' => ['name' => $branch->nombre],
            'period' => ['from' => $from, 'to' => $to],
            'generated_at' => $now->toIso8601String(),
            'summary' => (array) $summary,
            'products' => $allowed->pluck('nombre')->all(),
            'details' => $details,
            'page' => $page,
            'pages' => $pages,
        ];
    }
}
