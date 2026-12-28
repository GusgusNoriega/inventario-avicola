<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\CuentaFinanciera;
use App\Models\MovimientoCajaEfectivo;
use App\Models\Pago;
use App\Models\Pesada;
use App\Models\Tercero;
use App\Models\TerceroRole;
use App\Models\TicketDespacho;
use App\Models\TipoPollo;
use App\Support\FinancialMoney;
use App\Support\OperatingDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReportDataService
{
    public function __construct(
        private readonly CustomerProductAccountService $productAccounts,
        private readonly RetailPublicSale $publicSale,
    ) {}

    /** @return array<string, mixed> */
    public function publicRetailStatement(int $companyId, string $from, string $to, string $currency, array $productIds = []): array
    {
        // Solo para la presentación. No se crea una ficha ni se reasignan comprobantes.
        $label = new Tercero(['nombre_razon_social' => RetailPublicSale::LABEL.' · '.$currency]);

        return [
            ...$this->statement($companyId, $label, 'VENTA', 'cliente_id', $from, $to, true, $productIds, $currency),
            'public_currency' => $currency,
        ];
    }

    /** @return array<string, mixed> */
    public function customerStatement(int $companyId, int $customerId, string $from, string $to, array|int|null $productIds = null): array
    {
        $customer = Tercero::query()
            ->where('empresa_id', $companyId)
            ->findOrFail($customerId);

        return $this->statement($companyId, $customer, 'VENTA', 'cliente_id', $from, $to, true, (array) $productIds);
    }

    /** @return array<string, mixed> */
    public function providerStatement(int $companyId, int $providerId, string $from, string $to): array
    {
        $provider = Tercero::query()
            ->where('empresa_id', $companyId)
            ->findOrFail($providerId);

        return $this->statement($companyId, $provider, 'COMPRA', 'proveedor_id', $from, $to);
    }

    /**
     * Builds the daily collection sheet represented by the legacy Excel PDF.
     * The selected cut includes that day and the immediately preceding day;
     * older activity is folded into the opening balance.
     *
     * @return array<string, mixed>
     */
    public function collectionRouteTwo(
        int $companyId,
        string $date,
        string $currency = 'PEN',
    ): array {
        $timezone = $this->companyTimezone($companyId);
        $databaseTimezone = $this->databaseTimezone();
        $operatingCutoff = $this->companyCutoff($companyId);
        $cutoff = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone)->startOfDay();
        $from = $cutoff->subDay();
        $fromDate = $from->format('Y-m-d');
        $toDate = $cutoff->format('Y-m-d');
        [$databaseFrom, $databaseToExclusive] = $this->databasePeriodRange(
            $fromDate,
            $toDate,
            $timezone,
            $operatingCutoff,
        );
        $summaryRows = $this->customerDebtSummary(
            $companyId,
            $fromDate,
            $toDate,
            $currency,
        )['rows']->keyBy('customer_id');

        $documents = Comprobante::query()
            ->where('empresa_id', $companyId)
            ->where('operacion', Comprobante::OPERATION_SALE)
            ->where('moneda', $currency)
            ->whereBetween('fecha_emision', [$fromDate, $toDate])
            ->where(function (Builder $query) use ($databaseToExclusive): void {
                $query->whereIn('estado', [
                    Comprobante::STATUS_PENDING,
                    Comprobante::STATUS_PARTIAL,
                    Comprobante::STATUS_PAID,
                ])->orWhere(function (Builder $voided) use ($databaseToExclusive): void {
                    $voided->where('estado', Comprobante::STATUS_VOIDED)
                        ->where('anulada_at', '>=', $databaseToExclusive);
                });
            })
            ->orderBy('fecha_emision')
            ->orderBy('id')
            ->get();
        $details = DB::table('comprobante_detalles')
            ->whereIn('comprobante_id', $documents->pluck('id'))
            ->orderBy('id')
            ->get()
            ->groupBy('comprobante_id');
        $documentRows = $documents->flatMap(function (Comprobante $document) use ($details): Collection {
            $lines = $details->get($document->id, collect())->values();
            $documentEffect = FinancialMoney::normalize($document->total);
            if ($document->naturaleza === Comprobante::NATURE_CREDIT) {
                $documentEffect = FinancialMoney::subtract('0.00', $documentEffect);
            }

            if ($lines->isEmpty()) {
                return collect([[
                    'customer_id' => (int) $document->tercero_id,
                    'date' => $document->fecha_emision->format('Y-m-d'),
                    'sort' => $document->fecha_emision->format('Y-m-d').' 00:00:00-D-'
                        .str_pad((string) $document->id, 10, '0', STR_PAD_LEFT),
                    'detail' => $document->naturaleza === Comprobante::NATURE_CREDIT
                        ? 'DEVOLUCION'
                        : mb_strtoupper((string) ($document->tipo_documento ?: 'VENTA')),
                    'weight' => null,
                    'price' => null,
                    'marker' => '',
                    'outflow' => $documentEffect,
                    'inflow' => null,
                    'effect' => $documentEffect,
                    'kind' => $document->naturaleza === Comprobante::NATURE_CREDIT ? 'return' : 'sale',
                ]]);
            }

            $remaining = $documentEffect;

            return $lines->map(function (object $line, int $index) use ($document, $lines, &$remaining): array {
                $last = $index === $lines->count() - 1;
                if ($last) {
                    $effect = $remaining;
                } else {
                    $effect = FinancialMoney::normalize($line->subtotal ?? '0');
                    if ($document->naturaleza === Comprobante::NATURE_CREDIT) {
                        $effect = FinancialMoney::subtract('0.00', $effect);
                    }
                    $remaining = FinancialMoney::subtract($remaining, $effect);
                }
                $description = trim((string) ($line->descripcion ?: $document->tipo_documento ?: 'VENTA'));

                return [
                    'customer_id' => (int) $document->tercero_id,
                    'date' => $document->fecha_emision->format('Y-m-d'),
                    'sort' => $document->fecha_emision->format('Y-m-d').' 00:00:00-D-'
                        .str_pad((string) $document->id, 10, '0', STR_PAD_LEFT).'-'
                        .str_pad((string) $line->id, 10, '0', STR_PAD_LEFT),
                    'detail' => $document->naturaleza === Comprobante::NATURE_CREDIT
                        ? 'DEVOLUCION'
                        : mb_strtoupper($description),
                    'weight' => $line->peso_neto_kg,
                    'price' => $this->detailPrice($line),
                    'marker' => '',
                    'outflow' => $effect,
                    'inflow' => null,
                    'effect' => $effect,
                    'kind' => $document->naturaleza === Comprobante::NATURE_CREDIT ? 'return' : 'sale',
                ];
            });
        });

        $payments = Pago::query()
            ->select([
                'pagos.*',
                'collection_route.fecha_recepcion as route_received_date',
                'collection_route.referencia as route_collection_reference',
                'collection_route.codigo as route_collection_code',
            ])
            ->leftJoinSub(
                $this->collectionPaymentDetails($companyId),
                'collection_route',
                function ($join): void {
                    $join->on('collection_route.pago_id', '=', 'pagos.id')
                        ->on('collection_route.cliente_id', '=', 'pagos.cliente_id');
                },
            )
            ->where('pagos.empresa_id', $companyId)
            ->where('pagos.moneda', $currency)
            ->whereNotNull('pagos.cliente_id')
            ->whereNull('pagos.reversa_de_pago_id')
            ->where(function (Builder $dates) use (
                $fromDate,
                $toDate,
                $databaseFrom,
                $databaseToExclusive,
            ): void {
                $dates->where(function (Builder $received) use ($fromDate, $toDate): void {
                    $received->whereNotNull('collection_route.fecha_recepcion')
                        ->whereBetween('collection_route.fecha_recepcion', [$fromDate, $toDate]);
                })->orWhere(function (Builder $direct) use ($databaseFrom, $databaseToExclusive): void {
                    $direct->whereNull('collection_route.fecha_recepcion')
                        ->where('pagos.fecha_hora', '>=', $databaseFrom)
                        ->where('pagos.fecha_hora', '<', $databaseToExclusive);
                });
            })
            ->where(function (Builder $query) use ($databaseToExclusive): void {
                $query->where('pagos.estado', Pago::STATUS_REGISTERED)
                    ->orWhere(function (Builder $voided) use ($databaseToExclusive): void {
                        $voided->where('pagos.estado', Pago::STATUS_VOIDED)
                            ->where('pagos.anulada_at', '>=', $databaseToExclusive);
                    });
            })
            ->orderBy('pagos.fecha_hora')
            ->orderBy('pagos.id')
            ->get();
        $paymentRows = $payments->map(function (Pago $payment) use (
            $timezone,
            $databaseTimezone,
            $operatingCutoff,
        ): array {
            $effect = $this->customerPaymentEffect($payment);
            $isInflow = FinancialMoney::compare($effect, '0.00') < 0;
            $recordedAt = CarbonImmutable::parse(
                (string) $payment->getRawOriginal('fecha_hora'),
                $databaseTimezone,
            )->setTimezone($timezone);
            $receivedDate = trim((string) $payment->getAttribute('route_received_date'));
            $effectiveDate = $receivedDate !== ''
                ? $receivedDate
                : OperatingDate::forTimestamp($recordedAt, $operatingCutoff);
            $displayCode = collect([
                $payment->getAttribute('route_collection_reference'),
                $payment->getAttribute('route_collection_code'),
                $payment->referencia,
                $payment->codigo,
                'PG-'.$payment->id,
            ])->first(fn (mixed $value): bool => trim((string) $value) !== '');

            return [
                'customer_id' => (int) $payment->cliente_id,
                'date' => $effectiveDate,
                'sort' => $effectiveDate.' 01-'.$recordedAt->format('Y-m-d H:i:s').'-P-'
                    .str_pad((string) $payment->id, 10, '0', STR_PAD_LEFT),
                'detail' => mb_strtoupper((string) $displayCode),
                'weight' => null,
                'price' => null,
                'marker' => '-',
                'outflow' => $isInflow ? null : $effect,
                'inflow' => $isInflow ? FinancialMoney::subtract('0.00', $effect) : null,
                'effect' => $effect,
                'kind' => $isInflow ? 'payment' : 'refund',
            ];
        });
        $transactionsByCustomer = $documentRows
            ->concat($paymentRows)
            ->groupBy('customer_id');
        $financialCustomerIds = $summaryRows->keys()
            ->merge($transactionsByCustomer->keys())
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $customers = DB::table('terceros as tercero')
            ->where('tercero.empresa_id', $companyId)
            ->where(function ($query) use ($financialCustomerIds): void {
                $query->whereExists(function ($role): void {
                    $role->selectRaw('1')
                        ->from('tercero_roles as customer_role')
                        ->whereColumn('customer_role.tercero_id', 'tercero.id')
                        ->where('customer_role.rol', TerceroRole::CLIENT);
                });
                if ($financialCustomerIds->isNotEmpty()) {
                    $query->orWhereIn('tercero.id', $financialCustomerIds);
                }
            })
            ->orderBy('tercero.nombre_razon_social')
            ->orderBy('tercero.id')
            ->get(['tercero.id', 'tercero.nombre_razon_social'])
            ->map(function (object $customer) use ($summaryRows, $transactionsByCustomer): array {
                $transactions = $transactionsByCustomer
                    ->get((int) $customer->id, collect())
                    ->sortBy('sort')
                    ->values();
                $visibleEffect = $transactions->reduce(
                    fn (string $total, array $row): string => FinancialMoney::add($total, $row['effect']),
                    '0.00',
                );
                $targetBalance = FinancialMoney::normalize(
                    $summaryRows->get((int) $customer->id)['balance'] ?? '0.00',
                );
                $opening = FinancialMoney::subtract($targetBalance, $visibleEffect);
                $balance = $opening;
                $previousDate = null;
                $rowCount = $transactions->count();
                $rows = $transactions->map(function (array $row, int $index) use (
                    &$balance,
                    &$previousDate,
                    $rowCount,
                ): array {
                    $balance = FinancialMoney::add($balance, $row['effect']);
                    $row['balance'] = $balance;
                    $row['starts_new_day'] = $previousDate !== null && $previousDate !== $row['date'];
                    $row['is_last'] = $index === $rowCount - 1;
                    $previousDate = $row['date'];

                    return $row;
                });

                return [
                    'id' => (int) $customer->id,
                    'name' => (string) $customer->nombre_razon_social,
                    'opening' => $opening,
                    'rows' => $rows,
                    'balance' => $balance,
                ];
            });

        return [
            'date' => $toDate,
            'period_from' => $fromDate,
            'period_to' => $toDate,
            'currency' => $currency,
            'customers' => $customers,
        ];
    }

    // Una fila por comprobante, aunque coincidan varias líneas o productos.
    private function productSubtotals(array $productIds): QueryBuilder
    {
        return DB::table('comprobante_detalles')
            ->whereIn('tipo_pollo_id', $productIds)
            ->groupBy('comprobante_id')
            ->selectRaw('comprobante_id, SUM(subtotal) AS product_amount');
    }

    // La cuenta recibe el pago completo una sola vez. Cada ticket recibe solo su aplicación.
    private function applyTicketPayment(array &$balances, Collection $documents, float $effect): ?float
    {
        foreach ($documents as $document) {
            $amount = abs((float) $document->account_applied);
            $balances[$document->id] = round(($balances[$document->id] ?? 0) + ($effect < 0 ? -$amount : $amount), 2);
        }

        return $documents->count() === 1 ? $balances[$documents->first()->id] : null;
    }

    /** @return array<string, mixed> */
    public function customerDebtSummary(
        int $companyId,
        string $from,
        string $to,
        string $currency = 'PEN',
        array|int|null $productIds = null,
    ): array {
        $productIds = (array) $productIds;
        $account = $this->productAccounts->accountForProducts($productIds);
        $timezone = $this->companyTimezone($companyId);
        $databaseTimezone = $this->databaseTimezone();
        $operatingCutoff = $this->companyCutoff($companyId);
        [$databaseFrom, $databaseToExclusive] = $this->databasePeriodRange($from, $to, $timezone, $operatingCutoff);
        $toExclusive = CarbonImmutable::parse($databaseToExclusive, $databaseTimezone);
        $dayAfter = CarbonImmutable::parse($to)->addDay()->toDateString();
        $total = $account ? 'account_total' : 'total';
        $documentEffect = "CASE WHEN naturaleza = ? THEN -ABS({$total}) ELSE ABS({$total}) END";
        $periodEffect = static fn (string $effect): string => "SUM(CASE WHEN fecha_emision >= ? AND fecha_emision < ? THEN {$effect} ELSE 0 END)
                + SUM(CASE WHEN estado = ? AND anulada_at >= ? AND anulada_at < ? THEN -({$effect}) ELSE 0 END)";
        $periodBindings = [
            $from, $dayAfter, Comprobante::NATURE_CREDIT, Comprobante::STATUS_VOIDED,
            $databaseFrom, $databaseToExclusive, Comprobante::NATURE_CREDIT,
        ];
        // Solo se consolidan saldos cuando la selección abarca ambas cuentas.
        $documentBalances = DB::table('comprobantes')
            ->when($account, fn ($query) => $query->joinSub(
                $this->productAccounts->documentPortions($companyId, $account), 'portion', 'portion.account_document_id', '=', 'comprobantes.id'
            ))
            ->when($productIds, fn ($query) => $query->leftJoinSub(
                $this->productSubtotals($productIds), 'lines', 'lines.comprobante_id', '=', 'comprobantes.id'
            ))
            ->where('empresa_id', $companyId)
            ->where('operacion', Comprobante::OPERATION_SALE)
            ->where('moneda', $currency)
            ->where(function ($query): void {
                $query->whereIn('estado', [
                    Comprobante::STATUS_PENDING,
                    Comprobante::STATUS_PARTIAL,
                    Comprobante::STATUS_PAID,
                ])->orWhere(function ($voided): void {
                    $voided->where('estado', Comprobante::STATUS_VOIDED)
                        ->whereNotNull('anulada_at');
                });
            })
            ->where('fecha_emision', '<', $dayAfter)
            ->groupBy('tercero_id')
            ->select('tercero_id')
            ->selectRaw(
                "SUM(CASE WHEN fecha_emision < ? THEN {$documentEffect} ELSE 0 END)
                    + SUM(CASE WHEN estado = ? AND anulada_at < ? THEN -({$documentEffect}) ELSE 0 END)
                    AS opening_documents",
                [
                    $from,
                    Comprobante::NATURE_CREDIT,
                    Comprobante::STATUS_VOIDED,
                    $databaseFrom,
                    Comprobante::NATURE_CREDIT,
                ],
            )
            ->selectRaw($periodEffect($documentEffect).' AS period_debt', $periodBindings)
            ->when($productIds, fn ($query) => $query->selectRaw(
                $periodEffect('CASE WHEN naturaleza = ? THEN -ABS(COALESCE(product_amount, 0)) ELSE ABS(COALESCE(product_amount, 0)) END').' AS product_amount',
                $periodBindings,
            ))
            ->get()
            ->keyBy(fn (object $row): int => (int) $row->tercero_id);
        $this->applyHistoricalDocumentTransitions(
            $documentBalances,
            $companyId,
            $from,
            $to,
            $toExclusive,
            $currency,
            $timezone,
            $databaseTimezone,
            $operatingCutoff,
            $productIds,
            $account,
        );

        $negativePaymentTypes = [
            Pago::TYPE_CUSTOMER_COLLECTION,
            Pago::TYPE_RETAIL_COLLECTION,
            Pago::TYPE_DIRECT_PAYMENT,
            Pago::TYPE_CUSTOMER_DISCOUNT,
            Pago::TYPE_OPENING_BALANCE,
        ];
        $paymentTypePlaceholders = implode(', ', array_fill(0, count($negativePaymentTypes), '?'));
        $amount = $account ? 'COALESCE(portion.account_payment_amount, 0)' : 'payment.importe';
        $paymentSign = "CASE
            WHEN payment.tipo = ? THEN 1
            WHEN payment.tipo IN ({$paymentTypePlaceholders}) THEN -1
            WHEN payment.direccion = ? THEN -1
            ELSE 1
        END";
        $paymentEffect = "({$paymentSign}) * ABS({$amount})";
        $paymentEffectBindings = [
            Pago::TYPE_CUSTOMER_REFUND,
            ...$negativePaymentTypes,
            Pago::DIRECTION_INCOME,
        ];
        // Al anular un cobro histórico, otros abonos del mismo ticket mixto
        // pueden volver a cubrir General. El saldo inicial debe seguir siendo
        // el cierre anterior y la redistribución ocurre en la fecha de anulación.
        $recalculateOpening = $account && DB::table('pagos')
            ->where('empresa_id', $companyId)->where('moneda', $currency)
            ->whereNotNull('cliente_id')->whereNull('cuenta_cliente')
            ->where('estado', Pago::STATUS_VOIDED)
            ->where('anulada_at', '>=', $databaseFrom)->where('anulada_at', '<', $databaseToExclusive)
            ->exists();
        $paymentBalances = DB::table('pagos as payment')
            ->when($account, fn ($query) => $query->leftJoinSub(
                $this->productAccounts->paymentPortions($companyId, $account, cutoff: $databaseToExclusive),
                'portion', 'portion.account_payment_id', '=', 'payment.id'
            ))
            ->when($recalculateOpening, fn ($query) => $query->leftJoinSub(
                $this->productAccounts->paymentPortions($companyId, $account, cutoff: $databaseFrom),
                'previous', 'previous.account_payment_id', '=', 'payment.id'
            ))
            ->when($account, fn ($query) => $query->where(fn ($included) => $included
                ->whereNotNull('portion.account_payment_id')
                ->when($recalculateOpening, fn ($previous) => $previous->orWhereNotNull('previous.account_payment_id'))))
            ->leftJoinSub(
                $this->collectionPaymentDetails($companyId),
                'collection_detail',
                function ($join): void {
                    $join->on('collection_detail.pago_id', '=', 'payment.id')
                        ->on('collection_detail.cliente_id', '=', 'payment.cliente_id');
                },
            )
            ->where('payment.empresa_id', $companyId)
            ->where(function ($query): void {
                $query->where('payment.estado', Pago::STATUS_REGISTERED)
                    ->orWhere(function ($voided): void {
                        $voided->where('payment.estado', Pago::STATUS_VOIDED)
                            ->whereNotNull('payment.anulada_at');
                    });
            })
            ->whereNull('payment.reversa_de_pago_id')
            ->whereNotNull('payment.cliente_id')
            ->where('payment.moneda', $currency)
            ->where(function ($query) use ($to, $databaseToExclusive): void {
                $query->where(function ($received) use ($to): void {
                    $received->whereNotNull('collection_detail.fecha_recepcion')
                        ->where('collection_detail.fecha_recepcion', '<=', $to);
                })->orWhere(function ($deposited) use ($databaseToExclusive): void {
                    $deposited->whereNull('collection_detail.fecha_recepcion')
                        ->where('payment.fecha_hora', '<', $databaseToExclusive);
                });
            })
            ->groupBy('payment.cliente_id')
            ->select('payment.cliente_id')
            ->selectRaw(
                "SUM(CASE WHEN (
                        collection_detail.fecha_recepcion < ?
                        OR (collection_detail.fecha_recepcion IS NULL AND payment.fecha_hora < ?)
                    ) THEN {$paymentEffect} ELSE 0 END)
                    + SUM(CASE WHEN payment.estado = ? AND payment.anulada_at < ? THEN -({$paymentEffect}) ELSE 0 END)
                    AS opening_payments",
                [
                    $from,
                    $databaseFrom,
                    ...$paymentEffectBindings,
                    Pago::STATUS_VOIDED,
                    $databaseFrom,
                    ...$paymentEffectBindings,
                ],
            )
            ->selectRaw(
                "SUM(CASE WHEN (
                        collection_detail.fecha_recepcion BETWEEN ? AND ?
                        OR (
                            collection_detail.fecha_recepcion IS NULL
                            AND payment.fecha_hora >= ?
                            AND payment.fecha_hora < ?
                        )
                    ) THEN {$paymentEffect} ELSE 0 END)
                    + SUM(CASE WHEN payment.estado = ? AND payment.anulada_at >= ? AND payment.anulada_at < ? THEN -({$paymentEffect}) ELSE 0 END)
                    AS period_payment_effect",
                [
                    $from,
                    $to,
                    $databaseFrom,
                    $databaseToExclusive,
                    ...$paymentEffectBindings,
                    Pago::STATUS_VOIDED,
                    $databaseFrom,
                    $databaseToExclusive,
                    ...$paymentEffectBindings,
                ],
            )
            ->when($recalculateOpening, function ($query) use ($paymentSign, $paymentEffectBindings, $from, $databaseFrom): void {
                $query->selectRaw("SUM(CASE WHEN (
                        collection_detail.fecha_recepcion < ?
                        OR (collection_detail.fecha_recepcion IS NULL AND payment.fecha_hora < ?)
                    ) AND (payment.anulada_at IS NULL OR payment.anulada_at >= ?)
                    THEN ({$paymentSign}) * (COALESCE(previous.account_payment_amount, 0) - COALESCE(portion.account_payment_amount, 0))
                    ELSE 0 END) AS opening_adjustment",
                    [$from, $databaseFrom, $databaseFrom, ...$paymentEffectBindings]);
            })
            ->get()
            ->keyBy(fn (object $row): int => (int) $row->cliente_id);

        $customerIds = $documentBalances->keys()
            ->merge($paymentBalances->keys())
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $fields = [
            ...($productIds ? ['product_amount'] : []),
            'opening', 'period_debt', 'debt_to_date', 'payments', 'balance',
        ];
        $rows = DB::table('terceros as tercero')
            ->where('tercero.empresa_id', $companyId)
            ->whereIn('tercero.id', $customerIds)
            ->orderBy('tercero.nombre_razon_social')
            ->orderBy('tercero.id')
            ->get(['tercero.id', 'tercero.nombre_razon_social'])
            ->map(function (object $customer) use ($documentBalances, $paymentBalances, $productIds): array {
                $documents = $documentBalances->get((int) $customer->id);
                $payments = $paymentBalances->get((int) $customer->id);
                $opening = FinancialMoney::add(
                    FinancialMoney::normalize($documents?->opening_documents ?? '0'),
                    FinancialMoney::add(
                        FinancialMoney::normalize($payments?->opening_payments ?? '0'),
                        FinancialMoney::normalize($payments?->opening_adjustment ?? '0'),
                    ),
                );
                $periodDebt = FinancialMoney::normalize($documents?->period_debt ?? '0');
                $debtToDate = FinancialMoney::add($opening, $periodDebt);
                $periodPayments = FinancialMoney::subtract(
                    FinancialMoney::normalize($payments?->opening_adjustment ?? '0'),
                    FinancialMoney::normalize($payments?->period_payment_effect ?? '0'),
                );

                return [
                    'customer_id' => (int) $customer->id,
                    'customer' => (string) $customer->nombre_razon_social,
                    ...($productIds ? ['product_amount' => FinancialMoney::normalize($documents?->product_amount ?? 0)] : []),
                    'opening' => $opening,
                    'period_debt' => $periodDebt,
                    'debt_to_date' => $debtToDate,
                    'payments' => $periodPayments,
                    'balance' => FinancialMoney::subtract($debtToDate, $periodPayments),
                ];
            })
            ->filter(fn (array $row): bool => collect($fields)
                ->contains(fn (string $field): bool => FinancialMoney::compare($row[$field], '0.00') !== 0))
            ->values();

        $totals = collect($fields)->mapWithKeys(fn (string $field): array => [
            $field => $rows->reduce(
                fn (string $total, array $row): string => FinancialMoney::add($total, $row[$field]),
                '0.00',
            ),
        ])->all();

        return [
            'rows' => $rows,
            'totals' => $totals,
            'currency' => $currency,
        ];
    }

    /**
     * Replays prior void/restore cycles kept in the immutable audit log. The
     * current document row only retains the latest state and cannot represent
     * the days during which a restored ticket remained voided.
     *
     * @param  Collection<int, object>  $balances
     */
    private function applyHistoricalDocumentTransitions(
        Collection $balances,
        int $companyId,
        string $from,
        string $to,
        CarbonImmutable $toExclusive,
        string $currency,
        string $timezone,
        string $databaseTimezone,
        string $operatingCutoff,
        array $productIds,
        ?string $account,
    ): void {
        $documents = DB::table('comprobantes')
            ->when($account, fn ($query) => $query->joinSub(
                $this->productAccounts->documentPortions($companyId, $account), 'portion', 'portion.account_document_id', '=', 'comprobantes.id'
            ))
            ->when($productIds, fn ($query) => $query->leftJoinSub(
                $this->productSubtotals($productIds), 'lines', 'lines.comprobante_id', '=', 'comprobantes.id'
            ))
            ->where('empresa_id', $companyId)
            ->where('operacion', Comprobante::OPERATION_SALE)
            ->where('origen_clave', 'like', 'VENTA:TICKET:%')
            ->where('moneda', $currency)
            ->where('fecha_emision', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
            ->where(function ($query): void {
                $query->whereIn('estado', [
                    Comprobante::STATUS_PENDING,
                    Comprobante::STATUS_PARTIAL,
                    Comprobante::STATUS_PAID,
                ])->orWhere(function ($voided): void {
                    $voided->where('estado', Comprobante::STATUS_VOIDED)
                        ->whereNotNull('anulada_at');
                });
            })
            ->get([
                'id',
                'tercero_id',
                'operacion',
                'naturaleza',
                'moneda',
                $account ? 'account_total as total' : 'total',
                ...($productIds ? ['product_amount'] : []),
                'estado',
                'anulada_at',
            ])
            ->keyBy(fn (object $document): int => (int) $document->id);

        if ($documents->isEmpty()) {
            return;
        }

        $auditEvents = collect();
        foreach ($documents->keys()->chunk(500) as $documentIds) {
            $auditEvents = $auditEvents->concat(
                DB::table('auditoria_eventos')
                    ->where('empresa_id', $companyId)
                    ->where('entidad', 'comprobantes')
                    ->whereIn('entidad_id', $documentIds->map(fn (mixed $id): string => (string) $id)->all())
                    ->where('created_at', '<', $toExclusive)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get(['id', 'entidad_id', 'datos_antes', 'datos_despues', 'created_at']),
            );
        }

        foreach ($auditEvents->groupBy(fn (object $event): int => (int) $event->entidad_id) as $documentId => $events) {
            $document = $documents->get((int) $documentId);
            if (! $document) {
                continue;
            }

            $transitions = $events
                ->map(function (object $event) use ($timezone, $databaseTimezone, $operatingCutoff): ?array {
                    $before = $this->auditPayload($event->datos_antes);
                    $after = $this->auditPayload($event->datos_despues);
                    $beforeStatus = (string) ($before['estado'] ?? '');
                    $afterStatus = (string) ($after['estado'] ?? '');

                    if ($beforeStatus !== Comprobante::STATUS_VOIDED
                        && $afterStatus === Comprobante::STATUS_VOIDED) {
                        return [
                            'audit_id' => (int) $event->id,
                            'kind' => 'void',
                            'date' => OperatingDate::forTimestamp(
                                CarbonImmutable::parse((string) $event->created_at, $databaseTimezone)->setTimezone($timezone),
                                $operatingCutoff,
                            ),
                        ];
                    }
                    if ($beforeStatus === Comprobante::STATUS_VOIDED
                        && in_array($afterStatus, [
                            Comprobante::STATUS_PENDING,
                            Comprobante::STATUS_PARTIAL,
                            Comprobante::STATUS_PAID,
                        ], true)) {
                        return [
                            'audit_id' => (int) $event->id,
                            'kind' => 'restore',
                            'date' => OperatingDate::forTimestamp(
                                CarbonImmutable::parse((string) $event->created_at, $databaseTimezone)->setTimezone($timezone),
                                $operatingCutoff,
                            ),
                        ];
                    }

                    return null;
                })
                ->filter()
                ->values();

            $currentVoidAuditId = null;
            if ($document->estado === Comprobante::STATUS_VOIDED && $document->anulada_at !== null) {
                $currentVoidDate = OperatingDate::forTimestamp(
                    CarbonImmutable::parse((string) $document->anulada_at, $databaseTimezone)->setTimezone($timezone),
                    $operatingCutoff,
                );
                $currentVoidAuditId = $transitions
                    ->filter(fn (array $transition): bool => $transition['kind'] === 'void'
                        && $transition['date'] === $currentVoidDate)
                    ->pluck('audit_id')
                    ->last();
            }

            foreach ($transitions as $transition) {
                if ($transition['audit_id'] === $currentVoidAuditId) {
                    continue;
                }
                $eventDate = $transition['date'];
                if ($eventDate === '' || $eventDate > $to) {
                    continue;
                }
                $effect = $this->documentSnapshotEffect((array) $document);
                $adjustment = $transition['kind'] === 'void'
                    ? FinancialMoney::subtract('0.00', $effect)
                    : $effect;
                $field = $eventDate < $from ? 'opening_documents' : 'period_debt';
                $customerId = (int) $document->tercero_id;
                $row = $balances->get($customerId) ?? (object) [
                    'tercero_id' => $customerId,
                    'opening_documents' => '0.00',
                    'period_debt' => '0.00',
                ];
                $row->{$field} = FinancialMoney::add(
                    FinancialMoney::normalize($row->{$field} ?? '0'),
                    $adjustment,
                );
                if (isset($document->product_amount) && $eventDate >= $from) {
                    $productEffect = $this->documentSnapshotEffect([
                        'naturaleza' => $document->naturaleza, 'total' => $document->product_amount,
                    ]);
                    $row->product_amount = FinancialMoney::add(
                        FinancialMoney::normalize($row->product_amount ?? 0),
                        $transition['kind'] === 'void' ? FinancialMoney::subtract('0.00', $productEffect) : $productEffect,
                    );
                }
                $balances->put($customerId, $row);
            }
        }
    }

    /** @return array<string, mixed> */
    private function auditPayload(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            return (array) $value;
        }
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, mixed> $snapshot */
    private function documentSnapshotEffect(array $snapshot): string
    {
        $total = FinancialMoney::normalize($snapshot['total']);

        return ($snapshot['naturaleza'] ?? null) === Comprobante::NATURE_CREDIT
            ? FinancialMoney::subtract('0.00', $total)
            : $total;
    }

    /** @return array<string, mixed> */
    private function statement(
        int $companyId,
        Tercero $counterparty,
        string $operation,
        string $paymentPartyColumn,
        string $from,
        string $to,
        bool $abbreviateChickenTypes = false,
        array $productIds = [],
        ?string $publicCurrency = null,
    ): array {
        $timezone = $this->companyTimezone($companyId);
        $databaseTimezone = $this->databaseTimezone();
        $operatingCutoff = $this->companyCutoff($companyId);
        [$databaseFrom, $databaseToExclusive] = $operation === Comprobante::OPERATION_SALE
            ? $this->databasePeriodRange($from, $to, $timezone, $operatingCutoff)
            : [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->addDay()->startOfDay()];
        $paymentBase = $this->paymentQuery($companyId)
            ->select('pagos.*')
            ->where('pagos.'.$paymentPartyColumn, $counterparty->id);

        $dayAfter = CarbonImmutable::parse($to)->addDay()->toDateString();
        $account = $this->productAccounts->accountForProducts($productIds);
        if ($publicCurrency !== null) {
            $paymentBase->where('pagos.moneda', $publicCurrency)
                ->joinSub($this->publicSale->paymentAmounts($companyId, $account), 'portion', 'portion.pago_id', '=', 'pagos.id')
                ->addSelect('portion.account_payment_amount');
        } elseif ($account) {
            $paymentBase->joinSub(
                $this->productAccounts->paymentPortions($companyId, $account, $counterparty->id),
                'portion', 'portion.account_payment_id', '=', 'pagos.id'
            )->addSelect('portion.account_payment_amount');
        }
        $applications = $productIds
            ? $this->productAccounts->applications($companyId, $account, customerId: $counterparty->id)
                ->join('comprobantes as doc', 'doc.id', '=', 'app.comprobante_id')
                ->where('doc.empresa_id', $companyId)
                ->where('doc.tercero_id', $counterparty->id)
                ->when($publicCurrency !== null, fn ($q) => $q->whereIn('doc.id', RetailPublicSale::documentIds($companyId)))
                ->whereColumn('doc.moneda', 'pay.moneda')
                ->where('doc.operacion', Comprobante::OPERATION_SALE)
                ->where('doc.estado', '<>', Comprobante::STATUS_VOIDED)
                ->where('doc.fecha_emision', '<', $dayAfter)
                ->addSelect(['doc.id', 'doc.codigo'])
                ->get()->where('account_applied', '>', 0)->groupBy('pago_id')
            : collect();

        if ($operation === Comprobante::OPERATION_SALE) {
            $paymentBase->addSelect('collection_route.fecha_recepcion as route_received_date')
                ->leftJoinSub($this->collectionPaymentDetails($companyId), 'collection_route', function ($join): void {
                    $join->on('collection_route.pago_id', '=', 'pagos.id')
                        ->on('collection_route.cliente_id', '=', 'pagos.cliente_id');
                });
        }

        $documentBase = Comprobante::query()
            ->when($account, fn ($query) => $query->joinSub(
                $this->productAccounts->documentPortions($companyId, $account), 'portion', 'portion.account_document_id', '=', 'comprobantes.id'
            ))
            ->where('empresa_id', $companyId)
            ->where('tercero_id', $counterparty->id)
            ->when($publicCurrency !== null, fn ($q) => $q->where('comprobantes.moneda', $publicCurrency)
                ->whereIn('comprobantes.id', RetailPublicSale::documentIds($companyId)))
            ->where('operacion', $operation)
            ->where('estado', '<>', Comprobante::STATUS_VOIDED);
        $ticketBalances = [];
        $openingDocuments = (clone $documentBase)
            ->whereDate('fecha_emision', '<', $from)
            ->get(['id', 'naturaleza', $account ? 'account_total as total' : 'total'])
            ->sum(function (Comprobante $document) use ($productIds, &$ticketBalances): float {
                $effect = $this->documentEffect($document);
                if ($productIds) {
                    $ticketBalances[$document->id] = $effect;
                }

                return $effect;
            });

        $openingPayments = (clone $paymentBase)
            ->where(function (Builder $dates) use ($operation, $from, $databaseFrom): void {
                if ($operation === Comprobante::OPERATION_SALE) {
                    $dates->where('collection_route.fecha_recepcion', '<', $from)
                        ->orWhere(fn (Builder $direct) => $direct
                            ->whereNull('collection_route.fecha_recepcion')
                            ->where('pagos.fecha_hora', '<', $databaseFrom));
                } else {
                    $dates->where('pagos.fecha_hora', '<', $databaseFrom);
                }
            })
            ->get()
            ->sum(function (Pago $payment) use ($operation, $applications, &$ticketBalances): float {
                $effect = $this->paymentEffect($payment, $operation);
                if ($applications->has($payment->id)) {
                    $this->applyTicketPayment($ticketBalances, $applications->get($payment->id), $effect);
                }

                return $effect;
            });
        $opening = round($openingDocuments + $openingPayments, 2);

        $documents = $documentBase
            ->when($productIds, fn ($query) => $query->leftJoinSub(
                $this->productSubtotals($productIds), 'lines', 'lines.comprobante_id', '=', 'comprobantes.id'
            ))
            ->where('fecha_emision', '>=', $from)
            ->where('fecha_emision', '<', $dayAfter)
            ->orderBy('fecha_emision')
            ->orderBy('id')
            ->get();
        $details = DB::table('comprobante_detalles as detalle')
            ->leftJoin('tipos_pollo as tipo_pollo', 'tipo_pollo.id', '=', 'detalle.tipo_pollo_id')
            ->whereIn('detalle.comprobante_id', $documents->pluck('id'))
            ->when($productIds, fn ($query) => $query->where(fn ($lines) => $lines
                ->whereIn('detalle.tipo_pollo_id', $productIds)
                ->orWhereIn('detalle.comprobante_id', $documents->where('tipo_documento', 'SALDO_ANTERIOR')->modelKeys())))
            ->get([
                'detalle.*',
                'tipo_pollo.codigo as tipo_pollo_codigo',
            ])
            ->groupBy('comprobante_id');

        $transactions = $documents->map(function (Comprobante $document) use ($details, $operation, $abbreviateChickenTypes, $productIds): array {
            $lines = $details->get($document->id, collect());
            $hasProduct = ! $productIds || ($document->product_amount !== null && $document->tipo_documento !== 'SALDO_ANTERIOR');
            $effect = $this->documentEffect($document);
            $singlePrice = $lines->count() === 1
                || ($productIds && $lines->map(fn (object $line) => $this->detailPrice($line))->unique()->count() === 1);

            return [
                'date' => $document->fecha_emision->format('Y-m-d'),
                'sort' => $document->fecha_emision->format('Y-m-d').' 00:00:00-D-'.$document->id,
                'code' => $document->codigo,
                'type' => $document->naturaleza === Comprobante::NATURE_CREDIT
                    ? ($operation === Comprobante::OPERATION_SALE ? 'DEV' : 'NOTA / DEVOLUCION')
                    : ($productIds ? str_replace('_', ' ', $document->tipo_documento) : $document->tipo_documento),
                'detail' => ! $hasProduct && $lines->isEmpty() ? 'Otros productos' : $lines
                    ->map(fn (object $line): string => $abbreviateChickenTypes
                        ? $this->customerChickenTypeLabel($line->tipo_pollo_codigo, $line->descripcion)
                        : $line->descripcion)
                    ->unique()
                    ->implode(', '),
                'weight' => $hasProduct ? (float) $lines->sum('peso_neto_kg') : null,
                ...($productIds ? [
                    'document_id' => $document->id,
                    'product_amount' => $document->product_amount !== null
                        ? (float) $document->product_amount * ($document->naturaleza === Comprobante::NATURE_CREDIT ? -1 : 1)
                        : null,
                ] : []),
                'price' => $hasProduct && $singlePrice
                    ? (float) ($this->detailPrice($lines->first()) ?? 0)
                    : null,
                'debit' => $effect > 0 ? abs($effect) : 0,
                'credit' => $effect < 0 ? abs($effect) : 0,
                'effect' => $effect,
            ];
        });

        $payments = (clone $paymentBase)
            ->where(function (Builder $dates) use ($operation, $from, $to, $databaseFrom, $databaseToExclusive): void {
                if ($operation === Comprobante::OPERATION_SALE) {
                    $dates->whereBetween('collection_route.fecha_recepcion', [$from, $to])
                        ->orWhere(fn (Builder $direct) => $direct
                            ->whereNull('collection_route.fecha_recepcion')
                            ->where('pagos.fecha_hora', '>=', $databaseFrom)
                            ->where('pagos.fecha_hora', '<', $databaseToExclusive));
                } else {
                    $dates->where('pagos.fecha_hora', '>=', $databaseFrom)
                        ->where('pagos.fecha_hora', '<', $databaseToExclusive);
                }
            })
            ->with([
                'metodoPago',
                'cuentaOrigen.entidadFinanciera',
                'cuentaDestino.entidadFinanciera',
                ...($operation === Comprobante::OPERATION_PURCHASE ? [
                    'cobranzaDetalle:id,cobranza_id,pago_id',
                    'cobranzaPendiente:id,cobranza_id,pago_id',
                ] : []),
            ])
            ->orderBy('fecha_hora')
            ->orderBy('id')
            ->get()
            ->map(function (Pago $payment) use ($operation, $timezone, $databaseTimezone, $operatingCutoff, $productIds, $applications): array {
                $effect = $this->paymentEffect($payment, $operation);
                $recordedAt = $operation === Comprobante::OPERATION_SALE
                    ? CarbonImmutable::parse((string) $payment->getRawOriginal('fecha_hora'), $databaseTimezone)->setTimezone($timezone)
                    : CarbonImmutable::instance($payment->fecha_hora);
                $receivedDate = trim((string) $payment->getAttribute('route_received_date'));
                $date = $operation === Comprobante::OPERATION_SALE
                    ? ($receivedDate !== '' ? $receivedDate : OperatingDate::forTimestamp($recordedAt, $operatingCutoff))
                    : $recordedAt->toDateString();
                $account = $payment->cuentaDestino ?: $payment->cuentaOrigen;
                $destination = collect([
                    $account?->entidadFinanciera?->nombre_comercial ?: $account?->entidadFinanciera?->razon_social,
                    $account?->alias,
                ])->filter()->implode(' - ');
                $detail = $operation === Comprobante::OPERATION_SALE
                    ? collect([
                        $payment->metodoPago?->nombre ?: $payment->metodo,
                        $this->customerStatementAccountLabel($account),
                    ])->filter()->implode(' - ')
                    : collect([
                        $payment->metodoPago?->nombre ?: $payment->metodo,
                        $destination,
                        $payment->referencia,
                    ])->filter()->implode(' - ');

                $row = [
                    'date' => $date,
                    'sort' => $date.' 01-'.$recordedAt->format('Y-m-d H:i:s').'-P-'
                        .str_pad((string) $payment->id, 12, '0', STR_PAD_LEFT),
                    'code' => $payment->codigo ?: 'PG-'.$payment->id,
                    'type' => str_replace('_', ' ', $payment->tipo ?: $payment->direccion),
                    'detail' => $detail,
                    'weight' => null,
                    'price' => null,
                    'debit' => $effect > 0 ? abs($effect) : 0,
                    'credit' => $effect < 0 ? abs($effect) : 0,
                    'effect' => $effect,
                ];

                if ($productIds) {
                    $applied = $applications->get($payment->id, collect());
                    $row['applied_documents'] = $applied;
                    if ($applied->isNotEmpty()) {
                        $label = $applied->count() === 1 ? $applied->first()->codigo : $applied->count().' tickets';
                        $row['detail'] = $label.' · '.$detail;
                    }
                }

                if ($operation === Comprobante::OPERATION_PURCHASE) {
                    $row['payment_id'] = (int) $payment->id;
                    $row['collection_id'] = $payment->cobranzaDetalle?->cobranza_id
                        ?? $payment->cobranzaPendiente?->cobranza_id;
                }

                return $row;
            });

        if ($operation === Comprobante::OPERATION_PURCHASE) {
            $payments = $this->consolidateProviderCollectionRows($payments);
        }

        $balance = $opening;
        $rows = $transactions->concat($payments)
            ->sortBy('sort')
            ->values()
            ->map(function (array $row) use (&$balance, &$ticketBalances, $productIds): array {
                $balance = round($balance + $row['effect'], 2);
                $row['balance'] = $balance;
                if (isset($row['applied_documents'])) {
                    $row['ticket_balance'] = $this->applyTicketPayment($ticketBalances, $row['applied_documents'], $row['effect']);
                    unset($row['applied_documents']);
                } elseif ($productIds) {
                    $id = $row['document_id'];
                    $ticketBalances[$id] = round(($ticketBalances[$id] ?? 0) + $row['effect'], 2);
                    $row['ticket_balance'] = $ticketBalances[$id];
                }

                return $row;
            });

        return [
            'counterparty' => $counterparty,
            ...($productIds ? ['product_amount' => round($transactions->sum('product_amount'), 2)] : []),
            'opening' => $opening,
            'rows' => $rows,
            'charges' => $rows->sum('debit'),
            'credits' => $rows->sum('credit'),
            'balance' => $balance,
        ];
    }

    /** @return array<string, mixed> */
    public function salesByCustomer(int $companyId, string $from, string $to, array|int|null $productIds = null): array
    {
        $productIds = (array) $productIds;
        $tickets = TicketDespacho::query()
            ->where('estado', TicketDespacho::STATUS_CLOSED)
            ->whereHas('jornada', fn (Builder $query) => $query
                ->where('fecha_operativa', '>=', $from)
                ->where('fecha_operativa', '<', CarbonImmutable::parse($to)->addDay()->toDateString())
                ->whereHas('sucursal', fn (Builder $branch) => $branch->where('empresa_id', $companyId)))
            ->with(['jornada', 'clienteDestino', 'pesadas.tipoPollo', 'precios'])
            ->when($productIds, fn ($query) => $query->withWhereHas('pesadas', fn ($records) => $records
                ->where('estado', Pesada::STATUS_ACTIVE)
                ->whereIn('tipo_pollo_id', $productIds)))
            ->orderBy('id')
            ->get();

        $rows = collect();
        foreach ($tickets as $ticket) {
            $sign = $ticket->tipo_operacion === TicketDespacho::OPERATION_RETURN ? -1 : 1;
            $prices = $ticket->precios->keyBy('tipo_pollo_id');

            foreach ($ticket->pesadas->where('estado', Pesada::STATUS_ACTIVE)->groupBy('tipo_pollo_id') as $typeId => $weighings) {
                $recordedAt = $ticket->cerrado_at
                    ?: $weighings->sortByDesc('pesada_at')->first()?->pesada_at
                    ?: $ticket->created_at;
                $price = (float) ($prices->get((int) $typeId)?->precio_kg ?? 0);
                $net = (float) $weighings->sum('peso_neto_kg') * $sign;
                $key = implode(':', [
                    $ticket->id,
                    $typeId,
                ]);
                $existing = $rows->get($key, [
                    'customer_key' => $ticket->cliente_destino_id !== null
                        ? 'customer:'.$ticket->cliente_destino_id
                        : 'retail:unassigned',
                    'ticket_id' => (int) $ticket->id,
                    'product_id' => (int) $typeId,
                    'date_time' => $recordedAt?->format('Y-m-d H:i:s') ?? $ticket->jornada?->fecha_operativa?->startOfDay()->format('Y-m-d H:i:s'),
                    'customer' => $ticket->clienteDestino?->nombre_razon_social ?? 'VENTA MINORISTA SIN CLIENTE',
                    'channel' => $ticket->canal,
                    'product' => $weighings->first()?->tipoPollo?->nombre ?? 'Pollo',
                    'containers' => 0,
                    'birds' => 0,
                    'gross_weight' => 0,
                    'tare' => 0,
                    'returns' => 0,
                    'net_weight' => 0,
                    'amount' => 0,
                ]);
                if ($sign > 0) {
                    $existing['containers'] += (int) $weighings->sum('cantidad_javas') + (int) $weighings->sum('cantidad_bandejas');
                    $existing['birds'] += (int) $weighings->sum('cantidad_aves');
                    $existing['gross_weight'] += (float) $weighings->sum('peso_bruto_kg');
                    $existing['tare'] += (float) $weighings->sum('tara_total_kg');
                }
                $existing['returns'] += $sign < 0 ? abs((float) $weighings->sum('peso_neto_kg')) : 0;
                $existing['net_weight'] += $net;
                // El comprobante redondea cada pesada antes de sumar las líneas del producto.
                $existing['amount'] += $productIds
                    ? $sign * $weighings->sum(fn (Pesada $row): float => round((float) $row->peso_neto_kg * $price, 2))
                    : $net * $price;
                $rows->put($key, $existing);
            }
        }

        $rows = $rows->sortBy(fn (array $row): string => implode(':', [
            mb_strtolower($row['customer']),
            $row['customer_key'],
            $row['date_time'],
            str_pad((string) $row['ticket_id'], 20, '0', STR_PAD_LEFT),
            str_pad((string) $row['product_id'], 20, '0', STR_PAD_LEFT),
        ]))->values();
        $customerGroups = $rows
            ->groupBy('customer_key')
            ->map(function (Collection $customerRows): array {
                $netWeight = (float) $customerRows->sum('net_weight');
                $amount = (float) $customerRows->sum('amount');

                return [
                    'customer_key' => $customerRows->first()['customer_key'],
                    'customer' => $customerRows->first()['customer'],
                    'rows' => $customerRows->values(),
                    'subtotal' => [
                        'containers' => $customerRows->sum('containers'),
                        'birds' => $customerRows->sum('birds'),
                        'gross_weight' => $customerRows->sum('gross_weight'),
                        'tare' => $customerRows->sum('tare'),
                        'returns' => $customerRows->sum('returns'),
                        'net_weight' => $netWeight,
                        'weighted_price' => round($netWeight, 3) !== 0.0 ? $amount / $netWeight : null,
                        'amount' => $amount,
                    ],
                ];
            })
            ->values();

        return [
            'rows' => $rows,
            'customer_groups' => $customerGroups,
            'totals' => [
                'containers' => $rows->sum('containers'),
                'birds' => $rows->sum('birds'),
                'gross_weight' => $rows->sum('gross_weight'),
                'tare' => $rows->sum('tare'),
                'returns' => $rows->sum('returns'),
                'net_weight' => $rows->sum('net_weight'),
                'amount' => $rows->sum('amount'),
            ],
        ];
    }

    /** @param array<string, mixed> $filters @return array<string, mixed> */
    public function payments(int $companyId, string $from, string $to, array $filters = []): array
    {
        $query = $this->paymentQuery($companyId)
            ->whereBetween('fecha_hora', [
                CarbonImmutable::parse($from)->startOfDay(),
                CarbonImmutable::parse($to)->endOfDay(),
            ])
            ->when($filters['tipo'] ?? null, fn (Builder $builder, string $type) => $builder->where('tipo', $type))
            ->when($filters['estacion_minorista'] ?? null, fn (Builder $builder, int|string $station) => $builder->where('pagos.estacion_minorista', $station))
            ->when($filters['metodo_pago_id'] ?? null, fn (Builder $builder, int|string $id) => $builder->where('metodo_pago_id', $id))
            ->when($filters['cuenta_id'] ?? null, fn (Builder $builder, int|string $id) => $builder->where(
                fn (Builder $accounts) => $accounts
                    ->where('cuenta_origen_id', $id)
                    ->orWhere('cuenta_destino_id', $id)
            ))
            ->where(function (Builder $builder): void {
                $builder->whereDoesntHave('movimientoCajaEfectivo')
                    ->orWhereHas(
                        'movimientoCajaEfectivo',
                        fn (Builder $cashMovement) => $cashMovement
                            ->where('estado', MovimientoCajaEfectivo::STATUS_REGISTERED),
                    );
            })
            ->when($filters['usuario_id'] ?? null, function (Builder $builder, int|string $id): void {
                $builder->where(function (Builder $responsible) use ($id): void {
                    $responsible->whereHas(
                        'movimientoCajaEfectivo',
                        fn (Builder $cashMovement) => $cashMovement
                            ->where('estado', MovimientoCajaEfectivo::STATUS_REGISTERED)
                            ->where('created_by', $id),
                    )->orWhere(function (Builder $regularPayment) use ($id): void {
                        $regularPayment->whereDoesntHave('movimientoCajaEfectivo')
                            ->where('created_by', $id);
                    });
                });
            })
            ->with([
                'tercero', 'cliente', 'proveedor', 'metodoPago', 'creador',
                'cuentaOrigen.entidadFinanciera', 'cuentaDestino.entidadFinanciera',
                'movimientoCajaEfectivo.cliente',
                'movimientoCajaEfectivo.caja.entidadFinanciera',
                'movimientoCajaEfectivo.otraCaja.entidadFinanciera',
                'movimientoCajaEfectivo.creador',
            ])
            ->orderBy('fecha_hora')
            ->orderBy('id');

        $payments = $query->get();
        $rows = $payments->map(function (Pago $payment): array {
            $publicSale = $payment->estacion_minorista
                ? TicketDespacho::PUBLIC_SALE_LABEL.' · Minorista '.$payment->estacion_minorista
                : null;
            $cashMovement = $payment->movimientoCajaEfectivo;
            if ($cashMovement?->estado === MovimientoCajaEfectivo::STATUS_REGISTERED) {
                return $this->cashPaymentRow($payment, $cashMovement, $publicSale);
            }

            $party = $payment->cliente ?: $payment->proveedor ?: $payment->tercero;
            $account = $payment->cuentaDestino ?: $payment->cuentaOrigen;

            return [
                'date' => $payment->fecha_hora,
                'code' => $payment->codigo ?: 'PG-'.$payment->id,
                'counterparty' => $publicSale ?? $party?->nombre_razon_social
                    ?? ($payment->tipo === Pago::TYPE_RETAIL_COLLECTION ? TicketDespacho::PUBLIC_SALE_LABEL : 'MOVIMIENTO INTERNO'),
                'type' => str_replace('_', ' ', $payment->tipo ?: $payment->direccion),
                'method' => $payment->metodoPago?->nombre ?: $payment->metodo,
                'detail' => collect([
                    $account?->entidadFinanciera?->nombre_comercial ?: $account?->entidadFinanciera?->razon_social,
                    $account?->alias,
                    $payment->referencia,
                ])->filter()->implode(' - '),
                'user' => $payment->creador?->nombre ?? 'Sin usuario',
                'amount' => (float) $payment->importe,
                'flow' => $this->flow($payment),
            ];
        });

        return [
            'rows' => $rows,
            'income' => $rows->where('flow', 'INGRESO')->sum('amount'),
            'expense' => $rows->where('flow', 'EGRESO')->sum('amount'),
            'total' => $rows->sum('amount'),
        ];
    }

    /** @return array<string, mixed> */
    public function responsibleMovements(
        int $companyId,
        int $userId,
        string $from,
        string $to,
        ?int $accountId = null,
    ): array {
        $data = $this->payments($companyId, $from, $to, [
            'usuario_id' => $userId,
            'cuenta_id' => $accountId,
        ]);

        $data['collections'] = $data['rows']->filter(fn (array $row) => $row['flow'] === 'INGRESO')->values();
        $data['expenses'] = $data['rows']->filter(fn (array $row) => $row['flow'] === 'EGRESO')->values();
        $data['other'] = $data['rows']->filter(fn (array $row) => $row['flow'] === 'SIN_FLUJO')->values();
        $data['user_name'] = DB::table('usuarios')
            ->where('empresa_id', $companyId)
            ->where('id', $userId)
            ->value('nombre') ?: 'Usuario';

        return $data;
    }

    /** @return array<string, mixed> */
    private function cashPaymentRow(Pago $payment, MovimientoCajaEfectivo $cashMovement, ?string $publicSale): array
    {
        $isTransfer = $cashMovement->contraparte_tipo === MovimientoCajaEfectivo::COUNTERPART_CASH_REGISTER;

        return [
            'date' => $payment->fecha_hora,
            'code' => $cashMovement->codigo ?: $payment->codigo ?: 'PG-'.$payment->id,
            'counterparty' => $publicSale ?? $this->cashCounterparty($payment, $cashMovement),
            'type' => $isTransfer
                ? 'TRANSFERENCIA ENTRE CAJAS'
                : ($cashMovement->direccion === MovimientoCajaEfectivo::DIRECTION_INCOME
                    ? 'INGRESO DE CAJA'
                    : 'GASTO DE CAJA'),
            'method' => $payment->metodoPago?->nombre ?: $payment->metodo,
            'detail' => $cashMovement->detalle,
            'user' => $cashMovement->creador?->nombre ?? $payment->creador?->nombre ?? 'Sin usuario',
            'amount' => (float) $payment->importe,
            'flow' => $isTransfer ? Pago::DIRECTION_NO_FLOW : $cashMovement->direccion,
        ];
    }

    private function cashCounterparty(Pago $payment, MovimientoCajaEfectivo $cashMovement): string
    {
        return match ($cashMovement->contraparte_tipo) {
            MovimientoCajaEfectivo::COUNTERPART_CUSTOMER => $cashMovement->cliente?->nombre_razon_social
                ?? $payment->cliente?->nombre_razon_social
                ?? 'Cliente',
            MovimientoCajaEfectivo::COUNTERPART_CASH_REGISTER => $this->cashRegisterLabel($cashMovement->otraCaja),
            MovimientoCajaEfectivo::COUNTERPART_ADMINISTRATIVE => 'Administrativo',
            MovimientoCajaEfectivo::COUNTERPART_TRANSPORT => 'Transporte',
            MovimientoCajaEfectivo::COUNTERPART_DEPOSIT => 'Depósito',
            MovimientoCajaEfectivo::COUNTERPART_OTHER => $cashMovement->direccion === MovimientoCajaEfectivo::DIRECTION_INCOME
                ? 'Otro origen'
                : 'Otro destino',
            default => str_replace('_', ' ', ucfirst(strtolower($cashMovement->contraparte_tipo))),
        };
    }

    private function cashRegisterLabel(?CuentaFinanciera $cashRegister): string
    {
        return $cashRegister?->alias
            ?: $cashRegister?->entidadFinanciera?->nombre_comercial
            ?: $cashRegister?->entidadFinanciera?->razon_social
            ?: 'Otra caja';
    }

    /** @return Builder<Pago> */
    private function paymentQuery(int $companyId): Builder
    {
        return Pago::query()
            ->where('pagos.empresa_id', $companyId)
            ->where('pagos.estado', Pago::STATUS_REGISTERED)
            ->whereNull('pagos.reversa_de_pago_id');
    }

    private function documentEffect(Comprobante $document): float
    {
        return (float) ($document->account_total ?? $document->total)
            * ($document->naturaleza === Comprobante::NATURE_CREDIT ? -1 : 1);
    }

    private function detailPrice(object $line): mixed
    {
        return ($line->modo_precio ?? null) === 'POR_UNIDAD'
            ? ($line->precio_unitario ?? null)
            : ($line->precio_kg ?? null);
    }

    private function customerChickenTypeLabel(?string $code, string $description): string
    {
        return match ($code) {
            TipoPollo::CHICKEN_LIVE => 'PV',
            TipoPollo::CHICKEN_DEAD => 'PM',
            TipoPollo::CHICKEN_DRESSED => 'PP',
            TipoPollo::CHICKEN_PROCESSED => 'PB',
            default => $description,
        };
    }

    private function customerStatementAccountLabel(?CuentaFinanciera $account): ?string
    {
        if (! $account) {
            return null;
        }

        $type = match ($account->tipo) {
            CuentaFinanciera::TYPE_CASH => 'Caja',
            CuentaFinanciera::TYPE_WALLET => 'Billetera',
            CuentaFinanciera::TYPE_BANK => 'Banco',
            default => 'Cuenta',
        };

        return $type.': '.$account->alias;
    }

    private function collectionPaymentDetails(int $companyId): QueryBuilder
    {
        return DB::table('cobranza_detalles as detail')
            ->join('cobranzas as collection', 'collection.id', '=', 'detail.cobranza_id')
            ->where('collection.empresa_id', $companyId)
            ->select([
                'detail.pago_id',
                'detail.cliente_id',
                'detail.fecha_recepcion',
                'collection.referencia',
                'collection.codigo',
            ]);
    }

    private function customerPaymentEffect(Pago $payment): string
    {
        $amount = FinancialMoney::normalize($payment->account_payment_amount ?? $payment->importe);
        if (FinancialMoney::compare($amount, '0.00') < 0) {
            $amount = FinancialMoney::subtract('0.00', $amount);
        }

        $reducesDebt = in_array($payment->tipo, [
            Pago::TYPE_CUSTOMER_COLLECTION,
            Pago::TYPE_RETAIL_COLLECTION,
            Pago::TYPE_DIRECT_PAYMENT,
            Pago::TYPE_CUSTOMER_DISCOUNT,
            Pago::TYPE_OPENING_BALANCE,
        ], true) || (
            $payment->tipo !== Pago::TYPE_CUSTOMER_REFUND
            && $this->flow($payment) === Pago::DIRECTION_INCOME
        );

        return $reducesDebt ? FinancialMoney::subtract('0.00', $amount) : $amount;
    }

    /** @return array{string, string} */
    private function databasePeriodRange(string $from, string $to, string $timezone, string $cutoff): array
    {
        return OperatingDate::databaseRange($from, $to, $timezone, $this->databaseTimezone(), $cutoff);
    }

    private function companyCutoff(int $companyId): string
    {
        return (string) (DB::table('empresas')->where('id', $companyId)->value('hora_corte_operativo') ?: '21:00:00');
    }

    private function companyTimezone(int $companyId): string
    {
        return (string) (
            DB::table('empresas')->where('id', $companyId)->value('zona_horaria')
            ?: config('app.timezone', 'UTC')
        );
    }

    private function databaseTimezone(): string
    {
        $connection = DB::connection()->getName();

        return (string) (
            config("database.connections.{$connection}.timezone")
            ?: config('app.timezone', 'UTC')
        );
    }

    private function paymentEffect(Pago $payment, string $operation): float
    {
        if ($operation === Comprobante::OPERATION_SALE) {
            return (float) $this->customerPaymentEffect($payment);
        }

        return match ($payment->tipo) {
            Pago::TYPE_DIRECT_PAYMENT,
            Pago::TYPE_UNASSIGNED_DEPOSIT,
            Pago::TYPE_PROVIDER_PAYMENT,
            Pago::TYPE_PROVIDER_CREDIT => -abs((float) $payment->importe),
            default => $this->flow($payment) === Pago::DIRECTION_EXPENSE
                ? -abs((float) $payment->importe)
                : abs((float) $payment->importe),
        };
    }

    /**
     * Una cobranza dirigida a un proveedor conserva un Pago por cliente para
     * trazabilidad. En el estado de cuenta se representa como el deposito unico
     * que realmente recibio el proveedor.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function consolidateProviderCollectionRows(Collection $rows): Collection
    {
        return $rows
            ->groupBy(fn (array $row): string => $row['collection_id'] === null
                ? 'payment:'.$row['payment_id']
                : 'collection:'.$row['collection_id'])
            ->map(function (Collection $group): array {
                $row = $group->first();
                $effect = round((float) $group->sum('effect'), 2);

                $row['debit'] = $effect > 0 ? abs($effect) : 0;
                $row['credit'] = $effect < 0 ? abs($effect) : 0;
                $row['effect'] = $effect;
                unset($row['payment_id'], $row['collection_id']);

                return $row;
            })
            ->values();
    }

    private function flow(Pago $payment): string
    {
        if (in_array($payment->tipo, [
            Pago::TYPE_CUSTOMER_COLLECTION,
            Pago::TYPE_RETAIL_COLLECTION,
            Pago::TYPE_OPENING_BALANCE,
        ], true)) {
            return Pago::DIRECTION_INCOME;
        }

        if ($payment->tipo === Pago::TYPE_CUSTOMER_DISCOUNT) {
            return Pago::DIRECTION_NO_FLOW;
        }

        if (in_array($payment->tipo, [
            Pago::TYPE_PROVIDER_PAYMENT,
            Pago::TYPE_CUSTOMER_REFUND,
        ], true)) {
            return Pago::DIRECTION_EXPENSE;
        }

        return in_array($payment->direccion, [Pago::DIRECTION_INCOME, Pago::DIRECTION_EXPENSE], true)
            ? $payment->direccion
            : Pago::DIRECTION_NO_FLOW;
    }
}
