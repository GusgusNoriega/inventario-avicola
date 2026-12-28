<?php

namespace App\Services;

use App\Models\Balanza;
use App\Models\Comprobante;
use App\Models\Pago;
use App\Models\PagoAplicacion;
use App\Models\Pesada;
use App\Models\TicketDespacho;
use App\Support\FinancialMoney;
use App\Support\OperatingDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Cuenta de los despachos sin cliente de Minorista 2. */
final class RetailPublicSale
{
    public const LABEL = 'Venta público · Minorista 2';

    public function __construct(private readonly CustomerProductAccountService $accounts) {}

    // Solo identifica la opción en el catálogo. Nunca se buscan tickets ni pagos históricos por nombre.
    public static function isPublicName(?string $name): bool
    {
        return in_array(Str::upper(Str::ascii(Str::squish((string) $name))), [
            'VENTA PUBLICO', 'VENTA AL PUBLICO',
        ], true);
    }

    public static function documentIds(int $companyId): Builder
    {
        // Mismo orden que TicketDespacho::resolvedRetailStation(). Se consideran todas las
        // pesadas activas antes de filtrar productos. Las marcas contradictorias quedan fuera.
        return DB::table('comprobante_tickets as ct')
            ->join('comprobantes as doc', 'doc.id', '=', 'ct.comprobante_id')
            ->join('tickets_despacho as t', 't.id', '=', 'ct.ticket_id')
            ->join('jornadas_operativas as j', 'j.id', '=', 't.jornada_id')
            ->join('sucursales as s', 's.id', '=', 'j.sucursal_id')
            ->join('pesadas as w', 'w.ticket_id', '=', 't.id')
            ->leftJoin('ajustes_peso_minorista as a', 'a.id', '=', 'w.ajuste_peso_minorista_id')
            ->where('s.empresa_id', $companyId)
            ->where('doc.empresa_id', $companyId)
            ->where('doc.operacion', Comprobante::OPERATION_SALE)
            ->whereIn('doc.estado', [Comprobante::STATUS_PENDING, Comprobante::STATUS_PARTIAL, Comprobante::STATUS_PAID])
            ->whereNull('doc.tercero_id')
            ->whereNull('t.cliente_destino_id')
            ->where('t.canal', TicketDespacho::CHANNEL_RETAIL)
            ->where('t.estado', TicketDespacho::STATUS_CLOSED)
            ->where('w.estado', Pesada::STATUS_ACTIVE)
            ->groupBy('ct.comprobante_id')
            ->havingRaw('MAX(CASE WHEN w.origen_peso = ? THEN 1 ELSE 0 END) = 0
                AND (MAX(CASE WHEN w.origen_peso = ? THEN 1 ELSE 0 END) = 1
                    OR (MIN(a.estacion) = 2 AND MAX(a.estacion) = 2))',
                [Balanza::CODE_RETAIL_1, Balanza::CODE_RETAIL_2])
            ->select('ct.comprobante_id');
    }

    /** Un cobro marcado se cuenta entero. De los anteriores solo se conoce lo aplicado al módulo. */
    public function paymentAmounts(int $companyId, ?string $account): Builder
    {
        $tagged = DB::table('pagos as p')
            ->where('p.empresa_id', $companyId)
            ->where('p.tipo', Pago::TYPE_RETAIL_COLLECTION)
            ->whereNull('p.cliente_id')
            ->where('p.estacion_minorista', 2)
            ->where('p.estado', Pago::STATUS_REGISTERED)
            ->whereNull('p.reversa_de_pago_id')
            ->when($account, fn ($q) => $q->where('p.cuenta_cliente', $account))
            ->select('p.id as pago_id', 'p.importe as account_payment_amount');

        $legacy = $this->accounts->applications($companyId, $account)
            ->whereNull('pay.cliente_id')
            ->whereNull('pay.estacion_minorista')
            ->where('pay.tipo', Pago::TYPE_RETAIL_COLLECTION)
            ->whereIn('app.comprobante_id', self::documentIds($companyId));
        $applied = DB::query()->fromSub($legacy, 'applied')
            ->where('account_applied', '>', 0)
            ->groupBy('pago_id')
            ->selectRaw('pago_id, SUM(account_applied) as account_payment_amount');

        return $tagged->unionAll($applied);
    }

    /**
     * El módulo de un remanente solo se conoce cuando quedó registrado en el cobro.
     * Se descuentan todas las aplicaciones CXC, incluso las de tickets de otras jornadas.
     *
     * @return array<string, array<int, string>> Importes por moneda y módulo.
     */
    public function unappliedByStation(
        int $companyId,
        string $from,
        string $to,
        ?string $account,
        ?int $station,
        ?int $clientId,
    ): array {
        [$start, $end] = $this->periodRange($companyId, $from, $to);
        $payments = DB::table('pagos as p')
            ->leftJoin('pago_aplicaciones as a', fn ($join) => $join
                ->on('a.pago_id', '=', 'p.id')->where('a.lado', PagoAplicacion::SIDE_RECEIVABLE))
            ->where('p.empresa_id', $companyId)
            ->where('p.estado', Pago::STATUS_REGISTERED)
            ->whereNull('p.reversa_de_pago_id')
            ->where('p.fecha_hora', '>=', $start)->where('p.fecha_hora', '<', $end)
            ->where(fn ($modules) => $modules
                ->where(fn ($one) => $one->where('p.estacion_minorista', 1)
                    ->whereIn('p.tipo', [Pago::TYPE_CUSTOMER_COLLECTION, Pago::TYPE_RETAIL_COLLECTION]))
                ->orWhere(fn ($two) => $two->where('p.estacion_minorista', 2)
                    ->where('p.tipo', Pago::TYPE_RETAIL_COLLECTION)->whereNull('p.cliente_id')))
            ->when($station, fn ($q) => $q->where('p.estacion_minorista', $station))
            ->when($clientId, fn ($q) => $q->where('p.cliente_id', $clientId))
            ->when($account, fn ($q) => $q->where(fn ($accounts) => $accounts
                ->where('p.cuenta_cliente', $account)
                ->when($account === CustomerProductAccountService::GENERAL, fn ($general) => $general
                    ->orWhere(fn ($old) => $old->where('p.estacion_minorista', 1)->whereNull('p.cuenta_cliente')))))
            ->groupBy('p.id', 'p.moneda', 'p.estacion_minorista', 'p.importe')
            ->select('p.moneda', 'p.estacion_minorista')
            ->selectRaw('ROUND(p.importe - COALESCE(SUM(a.importe_aplicado), 0), 2) AS restante');

        $amounts = DB::query()->fromSub($payments, 'cobros')
            ->where('restante', '>', 0)
            ->groupBy('moneda', 'estacion_minorista')
            ->selectRaw('moneda, estacion_minorista, ROUND(SUM(restante), 2) AS importe')->get();
        $result = [];
        foreach ($amounts as $row) {
            $result[$row->moneda][(int) $row->estacion_minorista] = FinancialMoney::normalize($row->importe);
        }

        return $result;
    }

    /** @return array{string, string} */
    private function periodRange(int $companyId, string $from, string $to): array
    {
        $company = DB::table('empresas')->where('id', $companyId)->first();

        return OperatingDate::databaseRange(
            $from, $to, $company->zona_horaria ?: config('app.timezone'),
            config('database.connections.'.DB::connection()->getName().'.timezone') ?: config('app.timezone'),
            $company->hora_corte_operativo ?: '21:00:00',
        );
    }

    /** @return array<string, array<string, string>> Saldos por moneda, sin duplicar aplicaciones. */
    public function balances(int $companyId, ?string $account, ?string $from = null, ?string $to = null): array
    {
        $documents = DB::table('comprobantes as c')
            ->whereIn('c.id', self::documentIds($companyId))
            ->when($account, fn ($q) => $q->joinSub($this->accounts->documentPortions($companyId, $account),
                'portion', 'portion.account_document_id', '=', 'c.id'));
        $payments = DB::table('pagos as p')->joinSub($this->paymentAmounts($companyId, $account), 'amounts', 'amounts.pago_id', '=', 'p.id');
        $start = null;
        if ($from && $to) {
            [$start, $end] = $this->periodRange($companyId, $from, $to);
            $documents->where('c.fecha_emision', '<', CarbonImmutable::parse($to)->addDay()->toDateString());
            $payments->where('p.fecha_hora', '<', $end);
        }
        $amount = $account ? 'portion.account_total' : 'c.total';
        $effect = "CASE WHEN c.naturaleza = 'ABONO' THEN -{$amount} ELSE {$amount} END";
        $sales = $documents->groupBy('c.moneda')->select('c.moneda')
            ->selectRaw("SUM({$effect}) AS total, SUM(CASE WHEN c.fecha_emision < ? THEN {$effect} ELSE 0 END) AS prior", [$from])
            ->get()->keyBy('moneda');
        $collections = $payments->groupBy('p.moneda')->select('p.moneda')
            ->selectRaw('SUM(account_payment_amount) AS total, SUM(CASE WHEN p.fecha_hora < ? THEN account_payment_amount ELSE 0 END) AS prior', [$start])
            ->get()->keyBy('moneda');

        $result = [];
        foreach ($sales->keys()->merge($collections->keys())->unique() as $currency) {
            $sale = $sales->get($currency);
            $paid = $collections->get($currency);
            $result[$currency] = [
                'opening' => FinancialMoney::subtract($sale->prior ?? '0', $paid->prior ?? '0'),
                'sales' => FinancialMoney::subtract($sale->total ?? '0', $sale->prior ?? '0'),
                'payments' => FinancialMoney::subtract($paid->total ?? '0', $paid->prior ?? '0'),
                'balance' => FinancialMoney::subtract($sale->total ?? '0', $paid->total ?? '0'),
            ];
        }

        return $result;
    }
}
