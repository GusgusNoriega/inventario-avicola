<?php

namespace App\Services;

use App\Models\Pago;
use App\Support\FinancialMoney;
use Illuminate\Support\Facades\DB;

class FinancialCounterpartySummaryService
{
    public function __construct(private readonly CustomerProductAccountService $productAccounts) {}

    /**
     * @return array<string, mixed>
     */
    public function forCustomer(int $companyId, int $customerId, ?string $account = null): array
    {
        $currency = $this->companyCurrency($companyId);
        $documents = $account
            ? $this->customerAccountDocuments($companyId, $customerId, $currency, $account)
            : $this->documentTotals($companyId, $customerId, 'VENTA', $currency);
        $payments = $this->paymentTotals(
            $companyId,
            'cliente_id',
            $customerId,
            [
                Pago::TYPE_CUSTOMER_COLLECTION,
                Pago::TYPE_RETAIL_COLLECTION,
                Pago::TYPE_DIRECT_PAYMENT,
                Pago::TYPE_CUSTOMER_DISCOUNT,
            ],
            'CXC',
            $currency,
            $account,
        );
        $portfolio = FinancialMoney::subtract($documents['cargo_pendiente'], $documents['abono_pendiente']);
        $unapplied = $this->positiveDifference($payments['pagado'], $payments['aplicado']);

        return [
            'currency' => $currency,
            'documented' => $this->signedDocumentTotal($documents),
            'charges' => $documents['cargos'],
            'credits' => $documents['abonos'],
            'payments' => $payments['pagado'],
            'applied' => $payments['aplicado'],
            'unapplied' => $unapplied,
            'pending' => FinancialMoney::subtract($portfolio, $unapplied),
            'direct_to_providers' => $payments['directo'] ?? $this->sumPayments(
                $companyId,
                'cliente_id',
                $customerId,
                ['PAGO_DIRECTO'],
                $currency,
            ),
            'document_count' => $documents['cantidad'],
            'payment_count' => $payments['cantidad'],
        ];
    }

    private function customerAccountDocuments(int $companyId, int $customerId, string $currency, string $account): array
    {
        $documents = DB::table('comprobantes')
            ->where('empresa_id', $companyId)
            ->where('tercero_id', $customerId)
            ->where('operacion', 'VENTA')
            ->where('moneda', $currency)
            ->where('estado', '<>', 'ANULADO')
            ->get(['id', 'total', 'saldo_pendiente', 'naturaleza']);
        $portions = $this->productAccounts->documentBreakdowns($companyId, $documents, $account);
        $totals = ['cargos' => '0.00', 'abonos' => '0.00', 'cargo_pendiente' => '0.00', 'abono_pendiente' => '0.00', 'cantidad' => 0];
        foreach ($documents as $document) {
            $portion = $portions[$document->id];
            if (FinancialMoney::compare($portion['total'], '0.00') <= 0) {
                continue;
            }
            $type = $document->naturaleza === 'CARGO' ? 'cargo' : 'abono';
            $totals[$type.'s'] = FinancialMoney::add($totals[$type.'s'], $portion['total']);
            $totals[$type.'_pendiente'] = FinancialMoney::add($totals[$type.'_pendiente'], $portion['pending']);
            $totals['cantidad']++;
        }

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    public function forProvider(int $companyId, int $providerId, ?string $requestedCurrency = null): array
    {
        $currency = $requestedCurrency ?: $this->companyCurrency($companyId);
        $documents = $this->documentTotals($companyId, $providerId, 'COMPRA', $currency);
        $payments = $this->paymentTotals(
            $companyId,
            'proveedor_id',
            $providerId,
            Pago::PROVIDER_CREDIT_SOURCE_TYPES,
            'CXP',
            $currency,
        );
        $manualCredit = $this->paymentTotals(
            $companyId,
            'proveedor_id',
            $providerId,
            [Pago::TYPE_PROVIDER_CREDIT],
            'CXP',
            $currency,
        );
        $portfolio = FinancialMoney::subtract($documents['cargo_pendiente'], $documents['abono_pendiente']);
        $unapplied = $this->positiveDifference($payments['pagado'], $payments['aplicado']);
        $manualAvailable = $this->positiveDifference(
            $manualCredit['pagado'],
            $manualCredit['aplicado'],
        );
        $payable = $this->positiveDifference($portfolio, '0.00');
        $netPending = $this->positiveDifference($portfolio, $unapplied);
        $pendingCosts = DB::table('costos_compra_pesadas')
            ->where('proveedor_id', $providerId)
            ->where('estado', 'PENDIENTE')
            ->selectRaw('COUNT(*) as cantidad')
            ->selectRaw('COALESCE(SUM(peso_kg), 0) as peso_kg')
            ->first();

        return [
            'currency' => $currency,
            'documented' => $this->signedDocumentTotal($documents),
            'charges' => $documents['cargos'],
            'credits' => $documents['abonos'],
            'payments' => $payments['pagado'],
            'applied' => $payments['aplicado'],
            'unapplied' => $unapplied,
            'balance_in_favor' => $unapplied,
            'favor_balance' => $unapplied,
            'payable' => $payable,
            'pending' => $netPending,
            'paid_directly_by_clients' => $this->sumPayments(
                $companyId,
                'proveedor_id',
                $providerId,
                [Pago::TYPE_DIRECT_PAYMENT],
                $currency,
            ),
            'unassigned_collection_deposits' => $this->sumPayments(
                $companyId,
                'proveedor_id',
                $providerId,
                [Pago::TYPE_UNASSIGNED_DEPOSIT],
                $currency,
            ),
            'paid_by_company' => $this->sumPayments(
                $companyId,
                'proveedor_id',
                $providerId,
                [Pago::TYPE_PROVIDER_PAYMENT],
                $currency,
            ),
            'manual_credit' => $manualCredit['pagado'],
            'manual_credit_detail' => [
                'registered' => $manualCredit['pagado'],
                'applied' => $manualCredit['aplicado'],
                'available' => $manualAvailable,
            ],
            'document_count' => $documents['cantidad'],
            'payment_count' => $payments['cantidad'],
            'pending_costs' => [
                'count' => (int) ($pendingCosts->cantidad ?? 0),
                'weight_kg' => bcadd((string) ($pendingCosts->peso_kg ?? 0), '0', 3),
            ],
            'recent_direct_deposits' => $this->recentDirectDeposits($companyId, $providerId, $currency),
        ];
    }

    /**
     * @return array{cargos: string, abonos: string, cargo_pendiente: string, abono_pendiente: string, cantidad: int}
     */
    private function documentTotals(
        int $companyId,
        int $thirdPartyId,
        string $operation,
        string $currency,
    ): array {
        $row = DB::table('comprobantes')
            ->where('empresa_id', $companyId)
            ->where('tercero_id', $thirdPartyId)
            ->where('operacion', $operation)
            ->where('moneda', $currency)
            ->where('estado', '<>', 'ANULADO')
            ->selectRaw("COALESCE(SUM(CASE WHEN naturaleza = 'CARGO' THEN total ELSE 0 END), 0) as cargos")
            ->selectRaw("COALESCE(SUM(CASE WHEN naturaleza = 'ABONO' THEN total ELSE 0 END), 0) as abonos")
            ->selectRaw("COALESCE(SUM(CASE WHEN naturaleza = 'CARGO' THEN saldo_pendiente ELSE 0 END), 0) as cargo_pendiente")
            ->selectRaw("COALESCE(SUM(CASE WHEN naturaleza = 'ABONO' THEN saldo_pendiente ELSE 0 END), 0) as abono_pendiente")
            ->selectRaw('COUNT(*) as cantidad')
            ->first();

        return [
            'cargos' => FinancialMoney::normalize((string) ($row->cargos ?? 0)),
            'abonos' => FinancialMoney::normalize((string) ($row->abonos ?? 0)),
            'cargo_pendiente' => FinancialMoney::normalize((string) ($row->cargo_pendiente ?? 0)),
            'abono_pendiente' => FinancialMoney::normalize((string) ($row->abono_pendiente ?? 0)),
            'cantidad' => (int) ($row->cantidad ?? 0),
        ];
    }

    /**
     * @param  list<string>  $types
     * @return array{pagado: string, aplicado: string, cantidad: int, directo?: string}
     */
    private function paymentTotals(
        int $companyId,
        string $partyColumn,
        int $partyId,
        array $types,
        string $side,
        string $currency,
        ?string $account = null,
    ): array {
        $base = DB::table('pagos')
            ->where('empresa_id', $companyId)
            ->where($partyColumn, $partyId)
            ->whereIn('tipo', $types)
            ->where('moneda', $currency)
            ->where('estado', 'REGISTRADO')
            ->whereNull('reversa_de_pago_id');
        if ($account) {
            $base->joinSub($this->productAccounts->paymentPortions($companyId, $account, $partyId),
                'portion', 'portion.account_payment_id', '=', 'pagos.id');
            $totals = $base->selectRaw('COUNT(*) AS quantity, SUM(account_payment_amount) AS paid')
                ->selectRaw("SUM(CASE WHEN tipo = 'PAGO_DIRECTO' THEN account_payment_amount ELSE 0 END) AS direct")->first();
            $applied = $this->productAccounts->applications($companyId, $account, customerId: $partyId)
                ->where('pay.moneda', $currency)->whereIn('pay.tipo', $types)
                ->get()->reduce(fn ($sum, $row) => FinancialMoney::add($sum, FinancialMoney::normalize($row->account_applied)), '0.00');

            return [
                'pagado' => FinancialMoney::normalize($totals->paid ?? 0),
                'aplicado' => $applied,
                'cantidad' => (int) $totals->quantity,
                'directo' => FinancialMoney::normalize($totals->direct ?? 0),
            ];
        }
        $paid = (clone $base)->sum('importe');
        $count = (clone $base)->count();
        $applied = DB::table('pago_aplicaciones as aplicacion')
            ->join('pagos as pago', 'pago.id', '=', 'aplicacion.pago_id')
            ->where('pago.empresa_id', $companyId)
            ->where("pago.{$partyColumn}", $partyId)
            ->whereIn('pago.tipo', $types)
            ->where('pago.moneda', $currency)
            ->where('pago.estado', 'REGISTRADO')
            ->whereNull('pago.reversa_de_pago_id')
            ->where('aplicacion.lado', $side)
            ->sum('aplicacion.importe_aplicado');

        return [
            'pagado' => FinancialMoney::normalize((string) $paid),
            'aplicado' => FinancialMoney::normalize((string) $applied),
            'cantidad' => $count,
        ];
    }

    /** @param list<string> $types */
    private function sumPayments(
        int $companyId,
        string $partyColumn,
        int $partyId,
        array $types,
        string $currency,
    ): string {
        $total = DB::table('pagos')
            ->where('empresa_id', $companyId)
            ->where($partyColumn, $partyId)
            ->whereIn('tipo', $types)
            ->where('moneda', $currency)
            ->where('estado', 'REGISTRADO')
            ->whereNull('reversa_de_pago_id')
            ->sum('importe');

        return FinancialMoney::normalize((string) $total);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentDirectDeposits(int $companyId, int $providerId, string $currency): array
    {
        return DB::table('pagos as pago')
            ->join('terceros as cliente', 'cliente.id', '=', 'pago.cliente_id')
            ->leftJoin('cuentas_financieras as cuenta', 'cuenta.id', '=', 'pago.cuenta_destino_id')
            ->leftJoin('entidades_financieras as entidad', 'entidad.id', '=', 'cuenta.entidad_financiera_id')
            ->where('pago.empresa_id', $companyId)
            ->where('pago.proveedor_id', $providerId)
            ->where('pago.tipo', 'PAGO_DIRECTO')
            ->where('pago.moneda', $currency)
            ->where('pago.estado', 'REGISTRADO')
            ->whereNull('pago.reversa_de_pago_id')
            ->orderByDesc('pago.fecha_hora')
            ->orderByDesc('pago.id')
            ->limit(10)
            ->get([
                'pago.id',
                'pago.codigo',
                'pago.fecha_hora',
                'pago.importe',
                'pago.moneda',
                'pago.metodo',
                'pago.referencia',
                'cliente.id as cliente_id',
                'cliente.nombre_razon_social as cliente_nombre',
                'entidad.razon_social as entidad_nombre',
                'cuenta.alias as cuenta_alias',
            ])
            ->map(fn (object $payment): array => [
                'id' => (int) $payment->id,
                'code' => $payment->codigo,
                'paid_at' => $payment->fecha_hora,
                'amount' => FinancialMoney::normalize((string) $payment->importe),
                'currency' => $payment->moneda,
                'method' => $payment->metodo,
                'reference' => $payment->referencia,
                'client' => [
                    'id' => (int) $payment->cliente_id,
                    'name' => $payment->cliente_nombre,
                ],
                'destination' => trim(implode(' · ', array_filter([
                    $payment->entidad_nombre,
                    $payment->cuenta_alias,
                ]))),
            ])
            ->all();
    }

    /** @param array{cargos: string, abonos: string} $documents */
    private function signedDocumentTotal(array $documents): string
    {
        return FinancialMoney::subtract($documents['cargos'], $documents['abonos']);
    }

    private function positiveDifference(string $left, string $right): string
    {
        $difference = FinancialMoney::subtract($left, $right);

        return FinancialMoney::compare($difference, '0.00') > 0 ? $difference : '0.00';
    }

    private function companyCurrency(int $companyId): string
    {
        return (string) (DB::table('empresas')->where('id', $companyId)->value('moneda') ?: 'PEN');
    }
}
