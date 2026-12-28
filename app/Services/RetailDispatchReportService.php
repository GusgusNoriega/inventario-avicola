<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\Pago;
use App\Models\PagoAplicacion;
use App\Models\Pesada;
use App\Models\Tercero;
use App\Models\TerceroRole;
use App\Models\TicketDespacho;
use App\Support\FinancialMoney;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

    public function __construct(
        private readonly CustomerProductAccountService $accounts,
        private readonly RetailPublicSale $publicSale,
    ) {}

    /** @return Builder<TicketDespacho> */
    private function tickets(
        int $companyId,
        string $from,
        string $to,
        ?string $status,
        array $productIds,
        ?string $account,
    ): Builder {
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
                    ->whereIn('estado', [Comprobante::STATUS_PENDING, Comprobante::STATUS_PARTIAL, Comprobante::STATUS_PAID])
                    ->select('comprobantes.id', 'codigo', 'moneda', 'total', 'saldo_pendiente', 'estado', 'naturaleza')
                    ->when($productIds, fn ($query) => $query->addSelect([
                        'product_amount' => DB::table('comprobante_detalles')
                            ->whereColumn('comprobante_id', 'comprobantes.id')
                            ->whereIn('tipo_pollo_id', $productIds)
                            ->selectRaw('SUM(subtotal)'),
                    ]))
                    ->when($account === null, fn ($query) => $query->withSum([
                        'aplicacionesPago as descuentos' => fn ($applications) => $applications
                            ->where('lado', PagoAplicacion::SIDE_RECEIVABLE)
                            ->whereHas('pago', fn ($payment) => $payment->where('empresa_id', $companyId)
                                ->where('tipo', Pago::TYPE_CUSTOMER_DISCOUNT)
                                ->where('estado', Pago::STATUS_REGISTERED)
                                ->whereNull('reversa_de_pago_id')),
                    ], 'importe_aplicado')),
            ]);
    }

    /** @return array<string, mixed> */
    public function build(
        int $companyId,
        string $from,
        string $to,
        ?int $station = null,
        ?string $status = null,
        array|int|null $productIds = null,
        bool $onlyPublicTwo = false,
        ?int $clientId = null,
    ): array {
        $filter = self::PAYMENT_FILTERS[$status] ?? 'Todos los estados';
        if ($clientId !== null) {
            $name = Tercero::query()->where('empresa_id', $companyId)
                ->conRol(TerceroRole::CLIENT)->whereKey($clientId)->value('nombre_razon_social');
            if ($name === null) {
                throw ValidationException::withMessages(['cliente_id' => 'Selecciona un cliente de esta empresa.']);
            }
            $filter .= ' · '.$name;
        }

        $productIds = (array) $productIds;
        $account = $this->accounts->accountForProducts($productIds);
        if ($onlyPublicTwo) {
            $station = 2;
        }
        $rows = collect();
        $this->tickets($companyId, $from, $to, $status, $productIds, $account)
            ->when($onlyPublicTwo, fn ($query) => $query->whereNull('tickets_despacho.cliente_destino_id'))
            ->when($clientId !== null, fn ($query) => $query->where('tickets_despacho.cliente_destino_id', $clientId))
            ->chunkById(500, function (Collection $tickets) use ($companyId, $account, $rows, $productIds, $station, $status): void {
                $breakdowns = $account === null ? null : $this->accounts->documentBreakdowns(
                    $companyId, $tickets->pluck('comprobantes')->collapse(), $account,
                );
                $this->appendRows($rows, $tickets, $breakdowns, $productIds, $station, $status);
            }, 'tickets_despacho.id', 'id');

        $sections = $rows->sortBy([['date', 'asc'], ['ticket', 'asc']])
            ->groupBy(fn (array $row): string => (int) $row['is_return'].'-'.$row['currency'])
            ->sortKeys()
            ->map(fn (Collection $items): array => [
                'is_return' => $items->first()['is_return'],
                'currency' => $items->first()['currency'],
                'totals' => $this->totals($items, (bool) $productIds),
                'modules' => $items->groupBy('module')->sortKeys()->map(fn (Collection $group): array => [
                    'rows' => $group,
                    'totals' => $this->totals($group, (bool) $productIds),
                ]),
            ]);

        // Un cobro sin aplicar no tiene estado de ticket.
        $unapplied = $status ? [] : $this->publicSale->unappliedByStation(
            $companyId, $from, $to, $account, $station, $clientId,
        );

        return [
            'module' => $onlyPublicTwo ? RetailPublicSale::LABEL : (self::MODULES[$station] ?? 'Ambos módulos'),
            'filter' => $filter,
            'public_balances' => $clientId === null && $station !== 1 && ! $status
                ? $this->publicSale->balances($companyId, $account, $from, $to) : [],
            'summaries' => $this->summaries($sections, $unapplied, (bool) $productIds, ! $status),
            'sections' => $sections->values(),
        ];
    }

    /** Los cobros sin ticket solo afectan al resumen de salidas de su módulo y moneda. */
    private function summaries(Collection $sections, array $unapplied, bool $productFiltered, bool $allStatuses): Collection
    {
        // También puede haber un cobro en una jornada sin despachos.
        $empty = $this->totals(collect(), $productFiltered);
        $collections = collect(array_keys($unapplied))->mapWithKeys(fn ($currency) => [
            '0-'.$currency => ['is_return' => false, 'currency' => $currency, 'modules' => collect(), 'totals' => $empty],
        ]);

        $summaries = collect();
        foreach ($sections->union($collections)->sortKeys() as $section) {
            $currency = $section['currency'];
            $showNet = $allStatuses && ! $section['is_return'] && $currency;
            $rows = $section['modules']->map(fn (array $module) => $module['totals']);
            if ($showNet) {
                foreach ($unapplied[$currency] ?? [] as $station => $amount) {
                    $name = self::MODULES[$station];
                    $rows->put($name, [...$rows->get($name, $empty), 'unapplied' => $amount]);
                }
                $rows = $rows->sortKeys();
            }
            if ($rows->count() > 1) {
                $rows->put('Total', [
                    ...$section['totals'],
                    ...($showNet ? ['unapplied' => $this->sum($rows, 'unapplied')] : []),
                ]);
            }
            if ($showNet) {
                $rows = $rows->map(function (array $row) {
                    $row['unapplied'] ??= '0.00';
                    $row['net_balance'] = FinancialMoney::subtract($row['balance'], $row['unapplied']);

                    return $row;
                });
            }

            $summaries->push([
                'is_return' => $section['is_return'], 'currency' => $currency,
                'show_net' => $showNet, 'rows' => $rows,
            ]);
        }

        return $summaries;
    }

    private function appendRows(
        Collection $rows,
        Collection $tickets,
        ?array $breakdowns,
        array $productIds,
        ?int $station,
        ?string $status,
    ): void {
        $statuses = match ($status) {
            null => [],
            'CON_SALDO' => [Comprobante::STATUS_PENDING, Comprobante::STATUS_PARTIAL],
            default => [$status],
        };
        foreach ($tickets as $ticket) {
            // La estación se determina con todas las pesadas activas del ticket.
            $module = $ticket->resolvedRetailStation();
            $records = $productIds ? $ticket->pesadas->whereIn('tipo_pollo_id', $productIds) : $ticket->pesadas;
            if ($records->isEmpty() || ($station !== null && $module !== $station)) {
                continue;
            }

            $isReturn = $ticket->tipo_operacion === TicketDespacho::OPERATION_RETURN;
            $nature = $isReturn ? Comprobante::NATURE_CREDIT : Comprobante::NATURE_CHARGE;
            $document = $ticket->comprobantes->firstWhere('naturaleza', $nature);
            // Sin detalle valorizado no se puede acreditar un pago a la cuenta elegida.
            if ($breakdowns !== null && $document?->product_amount === null) {
                $document = null;
            }
            if ($document && $breakdowns !== null) {
                $amounts = $breakdowns[$document->id];
                $total = $amounts['total'];
                $balance = $amounts['pending'];
                $discount = $amounts['discount'];
                $paymentStatus = match (true) {
                    FinancialMoney::compare($balance, '0.00') === 0 => Comprobante::STATUS_PAID,
                    FinancialMoney::compare($balance, $total) < 0 => Comprobante::STATUS_PARTIAL,
                    default => Comprobante::STATUS_PENDING,
                };
            } else {
                $total = $document?->total;
                $balance = $document?->saldo_pendiente;
                $paymentStatus = $document?->estado;
                $discount = $document ? FinancialMoney::normalize($document->descuentos ?? 0) : null;
            }

            // Un ticket mixto puede estar pagado en una cuenta y pendiente en la otra.
            if ($statuses && ! in_array($paymentStatus, $statuses, true)) {
                continue;
            }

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
                'total' => $total,
                'discount' => $discount,
                'paid' => $document ? FinancialMoney::subtract(
                    FinancialMoney::subtract($total, $balance), $discount,
                ) : null,
                'balance' => $balance,
                'status' => $paymentStatus,
            ]);
        }
    }

    private function totals(Collection $rows, bool $productFiltered): array
    {
        return [
            'tickets' => $rows->count(),
            'trays' => $rows->sum('trays'),
            'birds' => $rows->sum('birds'),
            'weight' => $this->sum($rows, 'weight', 3),
            ...($productFiltered ? [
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
            number_format(0, $scale, '.', ''),
        );
    }
}
