<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\Pago;
use App\Models\PagoAplicacion;
use App\Models\Pesada;
use App\Models\TicketDespacho;
use App\Support\FinancialMoney;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RetailDispatchReportService
{
    public const MODULES = [
        1 => 'Despacho minorista 1',
        2 => 'Despacho minorista 2',
    ];

    public const PAYMENT_FILTERS = [
        'CON_SALDO' => 'Con saldo',
        Comprobante::STATUS_PAID => 'Pagado',
        Comprobante::STATUS_PARTIAL => 'Parcial',
        Comprobante::STATUS_PENDING => 'Pendiente',
    ];

    /** @return iterable<TicketDespacho> */
    private function tickets(int $companyId, string $from, string $to, ?string $status, array $productIds): iterable
    {
        $statuses = match ($status) {
            null => [Comprobante::STATUS_PENDING, Comprobante::STATUS_PARTIAL, Comprobante::STATUS_PAID],
            'CON_SALDO' => [Comprobante::STATUS_PENDING, Comprobante::STATUS_PARTIAL],
            default => [$status],
        };

        return TicketDespacho::query()
            ->join('jornadas_operativas as jornada', 'jornada.id', '=', 'tickets_despacho.jornada_id')
            ->join('sucursales as sucursal', 'sucursal.id', '=', 'jornada.sucursal_id')
            ->where('sucursal.empresa_id', $companyId)
            ->where('jornada.fecha_operativa', '>=', $from)
            ->where('jornada.fecha_operativa', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->where('tickets_despacho.canal', TicketDespacho::CHANNEL_RETAIL)
            ->where('tickets_despacho.estado', TicketDespacho::STATUS_CLOSED)
            ->when($productIds, fn ($query) => $query->whereHas('pesadas', fn ($records) => $records
                ->where('estado', Pesada::STATUS_ACTIVE)
                ->whereIn('tipo_pollo_id', $productIds)))
            ->when($status, fn ($query) => $query->where('tickets_despacho.tipo_operacion', TicketDespacho::OPERATION_DISPATCH))
            ->select([
                'tickets_despacho.id', 'tickets_despacho.codigo', 'tickets_despacho.canal',
                'tickets_despacho.cliente_destino_id', 'tickets_despacho.tipo_operacion', 'jornada.fecha_operativa',
            ])
            ->with([
                'clienteDestino' => fn ($query) => $query->where('empresa_id', $companyId)->select('id', 'nombre_razon_social'),
                'pesadas' => fn ($query) => $query->where('estado', Pesada::STATUS_ACTIVE)
                    ->select([
                        'ticket_id', 'origen_peso', 'ajuste_peso_minorista_id', 'tipo_pollo_id',
                        'cantidad_bandejas', 'cantidad_aves', 'peso_neto_kg',
                    ])
                    ->orderBy('numero')
                    ->with(['ajustePesoMinorista:id,estacion', 'tipoPollo:id,nombre']),
                'comprobantes' => fn ($query) => $query->where('empresa_id', $companyId)
                    ->where('operacion', Comprobante::OPERATION_SALE)
                    ->whereIn('estado', $statuses)
                    ->select('comprobantes.id', 'codigo', 'moneda', 'total', 'saldo_pendiente', 'estado', 'naturaleza')
                    ->when($productIds, fn ($query) => $query->addSelect([
                        'product_amount' => DB::table('comprobante_detalles')
                            ->whereColumn('comprobante_id', 'comprobantes.id')
                            ->whereIn('tipo_pollo_id', $productIds)
                            ->selectRaw('SUM(subtotal)'),
                    ]))
                    ->withSum([
                        'aplicacionesPago as descuentos' => fn ($applications) => $applications
                            ->where('lado', PagoAplicacion::SIDE_RECEIVABLE)
                            ->whereHas('pago', fn ($payment) => $payment->where('empresa_id', $companyId)
                                ->where('tipo', Pago::TYPE_CUSTOMER_DISCOUNT)
                                ->where('estado', Pago::STATUS_REGISTERED)
                                ->whereNull('reversa_de_pago_id')),
                    ], 'importe_aplicado'),
            ])
            ->lazyById(500, 'tickets_despacho.id', 'id');
    }

    /** @return array<string, mixed> */
    public function build(
        int $companyId,
        string $from,
        string $to,
        ?int $station = null,
        ?string $status = null,
        array|int|null $productIds = null,
    ): array {
        $productIds = (array) $productIds;
        $rows = collect();
        foreach ($this->tickets($companyId, $from, $to, $status, $productIds) as $ticket) {
            // La estación se determina con todas las pesadas activas del ticket.
            $module = $ticket->resolvedRetailStation();
            $records = $productIds ? $ticket->pesadas->whereIn('tipo_pollo_id', $productIds) : $ticket->pesadas;
            if ($records->isEmpty() || ($station !== null && $module !== $station)) {
                continue;
            }

            $isReturn = $ticket->tipo_operacion === TicketDespacho::OPERATION_RETURN;
            $nature = $isReturn ? Comprobante::NATURE_CREDIT : Comprobante::NATURE_CHARGE;
            $document = $ticket->comprobantes->firstWhere('naturaleza', $nature);
            if ($status !== null && ! $document) {
                continue;
            }

            // El saldo vigente ya incorpora anulaciones y cobros posteriores a la jornada.
            // Un descuento también reduce la deuda, pero no es dinero recibido.
            $discount = $document ? FinancialMoney::normalize($document->descuentos ?? 0) : null;
            $products = $records->groupBy('tipo_pollo_id')->map(fn (Collection $records) => [
                'name' => $records->first()->tipoPollo->nombre,
                'weight' => $this->sum($records, 'peso_neto_kg', 3),
            ])->values();
            $rows->push([
                'module' => self::MODULES[$module] ?? 'Módulo sin identificar',
                'date' => $ticket->fecha_operativa,
                'ticket' => $ticket->codigo,
                'document' => $document?->codigo,
                'customer' => $ticket->clienteDestino?->nombre_razon_social ?? TicketDespacho::PUBLIC_SALE_LABEL,
                'products' => $products,
                'trays' => (int) $records->sum('cantidad_bandejas'),
                'birds' => (int) $records->sum('cantidad_aves'),
                'weight' => $this->sum($products, 'weight', 3),
                'is_return' => $isReturn,
                'currency' => $document?->moneda,
                ...($productIds ? ['product_amount' => $document?->product_amount === null
                    ? null : FinancialMoney::normalize($document->product_amount)] : []),
                'total' => $document?->total,
                'discount' => $discount,
                'paid' => $document ? FinancialMoney::subtract(
                    FinancialMoney::subtract($document->total, $document->saldo_pendiente), $discount,
                ) : null,
                'balance' => $document?->saldo_pendiente,
                'status' => $document?->estado,
            ]);
        }

        $sections = $rows->sortBy([['date', 'asc'], ['ticket', 'asc']])
            ->groupBy(fn (array $row): string => (int) $row['is_return'].'-'.$row['currency'])
            ->sortKeys()
            ->map(fn (Collection $items): array => [
                'is_return' => $items->first()['is_return'],
                'currency' => $items->first()['currency'],
                'totals' => $this->totals($items),
                'modules' => $items->groupBy('module')->sortKeys()->map(fn (Collection $group): array => [
                    'rows' => $group,
                    'totals' => $this->totals($group),
                ]),
            ])->values();

        return [
            'module' => self::MODULES[$station] ?? 'Ambos módulos',
            'filter' => self::PAYMENT_FILTERS[$status] ?? 'Todos los estados',
            'sections' => $sections,
        ];
    }

    private function totals(Collection $rows): array
    {
        return [
            'tickets' => $rows->count(),
            'trays' => $rows->sum('trays'),
            'birds' => $rows->sum('birds'),
            'weight' => $this->sum($rows, 'weight', 3),
            ...(array_key_exists('product_amount', $rows->first()) ? [
                'product_amount' => $rows->containsStrict('product_amount', null) ? null : $this->sum($rows, 'product_amount'),
            ] : []),
            'total' => $this->sum($rows, 'total'),
            'discount' => $this->sum($rows, 'discount'),
            'paid' => $this->sum($rows, 'paid'),
            'balance' => $this->sum($rows, 'balance'),
        ];
    }

    private function sum(Collection $rows, string $field, int $scale = 2): string
    {
        return $rows->reduce(
            fn (string $sum, $row): string => bcadd($sum, (string) ($row[$field] ?? 0), $scale),
            '0',
        );
    }
}
