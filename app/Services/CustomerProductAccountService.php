<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\Pago;
use App\Models\PagoAplicacion;
use App\Models\TipoPollo;
use App\Support\FinancialMoney;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CustomerProductAccountService
{
    public const GENERAL = 'GENERAL';

    public const PAVO = 'PAVO';

    // Una selección que abarca las dos cuentas conserva la vista consolidada.
    public function accountForProducts(array $productIds): ?string
    {
        if (! $productIds) {
            return null;
        }

        $turkey = TipoPollo::query()->where('codigo', TipoPollo::TURKEY)->value('id');
        $ids = array_unique(array_map('intval', $productIds));
        if (! $turkey || ! in_array((int) $turkey, $ids, true)) {
            return self::GENERAL;
        }

        return count($ids) === 1 ? self::PAVO : null;
    }

    private function turkeyLines(int $companyId): Builder
    {
        return DB::table('comprobante_detalles as line')
            ->join('comprobantes as sale', 'sale.id', '=', 'line.comprobante_id')
            ->join('tipos_pollo as kind', 'kind.id', '=', 'line.tipo_pollo_id')
            ->where('sale.empresa_id', $companyId)
            ->where('sale.operacion', Comprobante::OPERATION_SALE)
            ->where('kind.codigo', TipoPollo::TURKEY);
    }

    private function turkeyTotals(int $companyId): Builder
    {
        return $this->turkeyLines($companyId)
            ->groupBy('line.comprobante_id')
            ->selectRaw('line.comprobante_id, ROUND(SUM(line.subtotal), 2) AS turkey_total');
    }

    /** Una sola fila por comprobante, incluso si el ticket tiene varias líneas de pavo. */
    public function documentPortions(int $companyId, string $account): Builder
    {
        $amount = $account === self::PAVO ? 'turkey_total' : 'ROUND(doc.total - COALESCE(turkey_total, 0), 2)';

        return DB::table('comprobantes as doc')
            ->leftJoinSub($this->turkeyTotals($companyId), 'turkey', 'turkey.comprobante_id', '=', 'doc.id')
            ->where('doc.empresa_id', $companyId)
            ->where('doc.operacion', Comprobante::OPERATION_SALE)
            ->whereRaw("{$amount} > 0")
            ->selectRaw("doc.id AS account_document_id, {$amount} AS account_total");
    }

    /**
     * Cada cobro sin cuenta cubre primero el saldo general disponible en orden
     * de alta. En Minorista 2, el pollo ya cobrado en General también reduce
     * ese saldo. Los cobros de Pavo y los anulados no lo consumen.
     */
    private function historicalTurkeyApplications(
        int $companyId,
        ?array $documentIds = null,
        ?int $customerId = null,
        ?string $cutoff = null,
    ): Builder
    {
        $prior = DB::table('pago_aplicaciones as current_app')
            ->join('pagos as current_pay', 'current_pay.id', '=', 'current_app.pago_id')
            ->join('comprobantes as doc', 'doc.id', '=', 'current_app.comprobante_id')
            ->joinSub($this->turkeyTotals($companyId), 'turkey', 'turkey.comprobante_id', '=', 'doc.id')
            ->leftJoin('pago_aplicaciones as prev_app', function ($join): void {
                $join->on('prev_app.comprobante_id', '=', 'current_app.comprobante_id')
                    ->on('prev_app.pago_id', '<', 'current_app.pago_id')
                    ->where('prev_app.lado', PagoAplicacion::SIDE_RECEIVABLE);
            })
            ->leftJoin('pagos as prev_pay', function ($join) use ($cutoff): void {
                $join->on('prev_pay.id', '=', 'prev_app.pago_id')
                    ->on('prev_pay.empresa_id', '=', 'current_pay.empresa_id')
                    ->whereNull('prev_pay.reversa_de_pago_id')
                    ->where(fn ($prior) => $prior->whereNull('prev_pay.cuenta_cliente')
                        ->orWhere(fn ($public) => $public->where('prev_pay.estacion_minorista', 2)
                            ->where('prev_pay.cuenta_cliente', self::GENERAL)
                            ->where('prev_pay.tipo', Pago::TYPE_RETAIL_COLLECTION)
                            ->whereNull('prev_pay.cliente_id')))
                    ->where(fn ($active) => $active->where('prev_pay.estado', Pago::STATUS_REGISTERED)
                        ->when($cutoff, fn ($asOf) => $asOf->orWhere('prev_pay.anulada_at', '>=', $cutoff)));
            })
            ->where('current_pay.empresa_id', $companyId)
            ->whereNull('current_pay.reversa_de_pago_id')
            ->whereNull('current_pay.cuenta_cliente')
            ->where('current_app.lado', PagoAplicacion::SIDE_RECEIVABLE)
            ->when($documentIds !== null, fn ($q) => $q->whereIntegerInRaw('current_app.comprobante_id', $documentIds))
            ->when($customerId, fn ($q) => $q->where('current_pay.cliente_id', $customerId))
            ->groupBy('current_app.pago_id', 'current_app.comprobante_id', 'current_app.importe_aplicado', 'doc.total', 'turkey.turkey_total')
            ->select(['current_app.pago_id', 'current_app.comprobante_id', 'current_app.importe_aplicado'])
            ->selectRaw('ROUND(doc.total - turkey.turkey_total -
                SUM(CASE WHEN prev_pay.id IS NOT NULL THEN prev_app.importe_aplicado ELSE 0 END), 2) AS general_remaining');

        return DB::query()->fromSub($prior, 'legacy')
            ->select(['pago_id', 'comprobante_id'])
            ->selectRaw('CASE WHEN general_remaining <= 0 THEN importe_aplicado
                WHEN general_remaining >= importe_aplicado THEN 0
                ELSE ROUND(importe_aplicado - general_remaining, 2) END AS turkey_applied');
    }

    /** El remanente histórico sin aplicación pertenece a la cuenta general. */
    public function paymentPortions(int $companyId, string $account, ?int $customerId = null, ?string $cutoff = null): Builder
    {
        $legacy = DB::query()->fromSub($this->historicalTurkeyApplications($companyId, null, $customerId, $cutoff), 'split')
            ->groupBy('pago_id')->selectRaw('pago_id, SUM(turkey_applied) AS turkey_paid');
        $historical = $account === self::PAVO ? 'COALESCE(turkey_paid, 0)' : 'ROUND(p.importe - COALESCE(turkey_paid, 0), 2)';

        return DB::table('pagos as p')
            ->leftJoinSub($legacy, 'legacy_payments', 'legacy_payments.pago_id', '=', 'p.id')
            ->where('p.empresa_id', $companyId)
            ->whereNull('p.reversa_de_pago_id')
            ->when($customerId, fn ($query) => $query->where('p.cliente_id', $customerId))
            ->where(fn ($query) => $query->where('p.cuenta_cliente', $account)
                ->orWhere(fn ($old) => $old->whereNull('p.cuenta_cliente')->whereRaw("{$historical} > 0")))
            ->selectRaw("p.id AS account_payment_id, CASE WHEN p.cuenta_cliente IS NULL THEN {$historical}
                ELSE p.importe END AS account_payment_amount");
    }

    /** Aplicaciones CXC vigentes. Nunca se incluyen las aplicaciones a proveedores de un pago directo. */
    public function applications(int $companyId, ?string $account, ?array $documentIds = null, ?int $customerId = null): Builder
    {
        $query = DB::table('pago_aplicaciones as app')
            ->join('pagos as pay', 'pay.id', '=', 'app.pago_id')
            ->where('pay.empresa_id', $companyId)
            ->where('pay.estado', Pago::STATUS_REGISTERED)
            ->whereNull('pay.reversa_de_pago_id')
            ->where('app.lado', PagoAplicacion::SIDE_RECEIVABLE)
            ->when($documentIds !== null, fn ($q) => $q->whereIntegerInRaw('app.comprobante_id', $documentIds))
            ->when($customerId, fn ($q) => $q->where('pay.cliente_id', $customerId))
            ->select(['app.pago_id', 'app.comprobante_id', 'pay.tipo', 'app.importe_aplicado']);
        if ($account === null) {
            return $query->selectRaw('app.importe_aplicado AS account_applied');
        }

        $legacy = $this->historicalTurkeyApplications($companyId, $documentIds, $customerId);
        $amount = $account === self::PAVO ? 'COALESCE(turkey_applied, 0)' : 'ROUND(app.importe_aplicado - COALESCE(turkey_applied, 0), 2)';

        return $query->leftJoinSub($legacy, 'portions', fn ($join) => $join
            ->on('portions.pago_id', '=', 'app.pago_id')->on('portions.comprobante_id', '=', 'app.comprobante_id'))
            ->selectRaw("CASE WHEN pay.cuenta_cliente IS NULL THEN {$amount}
                WHEN pay.cuenta_cliente = ? THEN app.importe_aplicado ELSE 0 END AS account_applied", [$account]);
    }

    /** @return array<int, string> */
    public function documentAmounts(int $companyId, iterable $documents, string $account, bool $lock = false): array
    {
        $documents = collect($documents)->keyBy('id');
        if ($documents->isEmpty()) {
            return [];
        }
        $turkey = $this->turkeyLines($companyId)
            ->whereIntegerInRaw('line.comprobante_id', $documents->keys()->all())
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['line.comprobante_id', 'line.subtotal'])
            ->groupBy('comprobante_id')
            ->map(fn ($lines) => $lines->reduce(fn ($sum, $line) => FinancialMoney::add($sum, (string) $line->subtotal), '0.00'));

        return $documents->map(function ($document) use ($turkey, $account): string {
            $amount = $turkey->get($document->id, '0.00');

            return $account === self::PAVO ? $amount : FinancialMoney::subtract((string) $document->total, $amount);
        })->all();
    }

    /** @return array<int, array{total:string,pending:string,discount:string}> */
    public function documentBreakdowns(int $companyId, iterable $documents, string $account, bool $lock = false): array
    {
        $documents = collect($documents)->keyBy('id');
        if ($documents->isEmpty()) {
            return [];
        }
        $totals = $this->documentAmounts($companyId, $documents, $account, $lock);
        $applications = $this->applications($companyId, $account, $documents->keys()->all())
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get()->groupBy('comprobante_id');
        $results = [];
        foreach ($documents as $id => $document) {
            $pending = $totals[$id];
            $discount = '0.00';
            foreach ($applications->get($id, []) as $application) {
                $amount = FinancialMoney::normalize($application->account_applied);
                $pending = FinancialMoney::subtract($pending, $amount);
                if ($application->tipo === Pago::TYPE_CUSTOMER_DISCOUNT) {
                    $discount = FinancialMoney::add($discount, $amount);
                }
            }
            $remaining = FinancialMoney::normalize($document->saldo_pendiente);
            if (FinancialMoney::compare($pending, $remaining) > 0) {
                $pending = $remaining;
            }
            $results[$id] = [
                'total' => $totals[$id],
                'pending' => FinancialMoney::compare($pending, '0.00') > 0 ? $pending : '0.00',
                'discount' => $discount,
            ];
        }

        return $results;
    }

    /** @return array<int, string> */
    public function pendingAmounts(int $companyId, iterable $documents, string $account, bool $lock = false): array
    {
        return array_map(fn ($row) => $row['pending'], $this->documentBreakdowns($companyId, $documents, $account, $lock));
    }

    public function assertApplicationsFit(int $companyId, int $documentId): void
    {
        $document = DB::table('comprobantes')->where('empresa_id', $companyId)->where('id', $documentId)
            ->whereColumn('saldo_pendiente', '<', 'total')->lockForUpdate()->first(['id', 'total', 'saldo_pendiente']);
        if (! $document) {
            return;
        }
        $turkeyTotal = $this->documentAmounts($companyId, [$document], self::PAVO, true)[$documentId];
        $turkeyPaid = $this->applications($companyId, self::PAVO, [$documentId])
            ->lockForUpdate()->get()
            ->reduce(fn ($sum, $row) => FinancialMoney::add($sum, FinancialMoney::normalize($row->account_applied)), '0.00');
        $turkeyPending = FinancialMoney::subtract($turkeyTotal, $turkeyPaid);
        if (FinancialMoney::compare($turkeyPending, '0.00') < 0
            || FinancialMoney::compare($turkeyPending, (string) $document->saldo_pendiente) > 0) {
            throw ValidationException::withMessages([
                'importe' => 'El cambio dejaría la cuenta Pavo o General por debajo de sus pagos aplicados. Revisa los cobros de este ticket.',
            ]);
        }
    }
}
