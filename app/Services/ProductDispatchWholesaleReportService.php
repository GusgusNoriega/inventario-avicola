<?php

namespace App\Services;

use App\Models\ProductDispatchReception;
use App\Models\TicketDespachoProducto;
use App\Support\FinancialMoney;
use App\Support\ProductReceptionBarcode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductDispatchWholesaleReportService
{
    private const PAGE_SIZE = 25;

    public function __construct(private readonly DispatchProductCatalogService $catalog) {}

    /**
     * @param  array{date_from: string, date_to: string, product_id?: int|null, client_id?: int|null, section?: string, page?: int}  $filters
     * @return array<string, mixed>
     */
    public function report(int $companyId, object $branch, array $filters, bool $export = false): array
    {
        $timezone = $branch->zona_horaria ?: config('app.timezone');
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $filters['date_from'], $timezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $filters['date_to'], $timezone)->addDay();
        $productId = isset($filters['product_id']) ? (int) $filters['product_id'] : null;
        $section = $filters['section'] ?? 'summary';
        $clientId = isset($filters['client_id']) ? (int) $filters['client_id'] : null;
        if ($clientId !== null && $section === 'receipts') {
            throw ValidationException::withMessages(['client_id' => 'Las entradas de recepción no tienen cliente.']);
        }
        $client = $this->catalog->reportClient($companyId, $branch->id, [TicketDespachoProducto::TRUCK_STATION], $clientId);

        // Recepción guarda la hora local de la sucursal. Los tickets guardan now() en la zona de la aplicación.
        $receipts = DB::table('recepciones_despacho_productos as r')
            ->where('r.empresa_id', $companyId)
            ->where('r.sucursal_id', $branch->id)
            ->whereNull('r.deleted_at')
            ->where('r.recibido_at', '>=', $start)
            ->where('r.recibido_at', '<', $end)
            ->when($productId, fn (Builder $query) => $query->where('r.producto_despacho_id', $productId));
        $dispatches = DB::table('tickets_despacho_productos as t')
            ->join('pesadas_despacho_productos as w', 'w.ticket_despacho_producto_id', '=', 't.id')
            ->where('t.empresa_id', $companyId)
            ->where('t.sucursal_id', $branch->id)
            ->where('t.puesto', TicketDespachoProducto::TRUCK_STATION)
            ->where('t.estado', TicketDespachoProducto::STATUS_REGISTERED)
            ->when($clientId, fn (Builder $query) => $query->where('t.cliente_id', $clientId))
            ->where('t.registrado_at', '>=', $start->setTimezone(config('app.timezone')))
            ->where('t.registrado_at', '<', $end->setTimezone(config('app.timezone')))
            ->when($productId, fn (Builder $query) => $query->where('w.producto_despacho_id', $productId));

        $summary = $this->emptyTotals();
        $products = [];
        if ($section !== 'dispatches' && ! $client) {
            $groups = (clone $receipts)
                ->select('r.producto_despacho_id', 'r.producto_nombre_snapshot')
                ->selectRaw('COUNT(*) as labels, SUM(r.peso_kg) as weight_kg')
                ->groupBy('r.producto_despacho_id', 'r.producto_nombre_snapshot')->get();
            foreach ($groups as $group) {
                $this->accumulate($products, $summary, $group, 'received');
            }
        }
        if ($section !== 'receipts') {
            $groups = (clone $dispatches)
                ->select('w.producto_despacho_id', 'w.producto_nombre_snapshot', 't.moneda')
                ->selectRaw('COUNT(*) as labels, SUM(w.peso_neto_kg) as weight_kg, SUM(w.importe) as amount')
                ->groupBy('w.producto_despacho_id', 'w.producto_nombre_snapshot', 't.moneda')->get();
            foreach ($groups as $group) {
                $this->accumulate($products, $summary, $group, 'dispatched');
            }
        }

        $summary['product_count'] = count($products);
        $summary['ticket_count'] = $summary['dispatched_count'] > 0
            ? (clone $dispatches)->distinct()->count('t.id') : 0;
        $summary['amounts'] = array_values($summary['amounts']);
        foreach ($products as &$product) {
            $product['product_name'] = implode(' / ', array_keys($product['names']));
            unset($product['names']);
            $product['amounts'] = array_values($product['amounts']);
        }
        unset($product);
        usort($products, static fn (array $a, array $b): int => strnatcasecmp($a['product_name'], $b['product_name'])
            ?: $a['product_id'] <=> $b['product_id']);

        $details = [];
        $pagination = null;
        if ($section !== 'summary') {
            $incoming = $section === 'receipts';
            $total = $summary[$incoming ? 'received_count' : 'dispatched_count'];
            $query = $incoming ? $receipts : $dispatches;
            if (! $export) {
                $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
                $page = min((int) ($filters['page'] ?? 1), $lastPage);
                $query->forPage($page, self::PAGE_SIZE);
                $pagination = ['page' => $page, 'last_page' => $lastPage, 'per_page' => self::PAGE_SIZE, 'total' => $total];
            }
            $details = $incoming ? $this->receiptDetails($query) : $this->dispatchDetails($query, $timezone);
        }

        $now = CarbonImmutable::now($timezone);

        return [
            'period' => ['from' => $filters['date_from'], 'to' => $filters['date_to']],
            'product_id' => $productId,
            'client_id' => $clientId,
            'client' => $client,
            'section' => $section,
            'branch' => ['id' => (int) $branch->id, 'name' => $branch->nombre, 'timezone' => $timezone],
            'today' => $now->toDateString(),
            'generated_at' => $now->toIso8601String(),
            'summary' => $summary,
            'products' => $products,
            'details' => $details,
            'pagination' => $pagination,
        ];
    }

    private function emptyTotals(): array
    {
        return [
            'received_count' => 0, 'received_weight_kg' => '0.000',
            'dispatched_count' => 0, 'dispatched_weight_kg' => '0.000',
            'amounts' => [],
        ];
    }

    private function accumulate(array &$products, array &$summary, object $group, string $direction): void
    {
        $id = (int) $group->producto_despacho_id;
        $products[$id] ??= ['product_id' => $id, ...$this->emptyTotals()];
        $products[$id]['names'][$group->producto_nombre_snapshot] = true;
        $this->addTotals($products[$id], $group, $direction);
        $this->addTotals($summary, $group, $direction);
    }

    private function addTotals(array &$totals, object $group, string $direction): void
    {
        $totals[$direction.'_count'] += (int) $group->labels;
        $key = $direction.'_weight_kg';
        $weight = is_float($group->weight_kg) ? number_format($group->weight_kg, 3, '.', '') : (string) $group->weight_kg;
        $totals[$key] = bcadd($totals[$key], $weight, 3);
        if (isset($group->moneda)) {
            $currency = strtoupper($group->moneda);
            $totals['amounts'][$currency] = [
                'currency' => $currency,
                'amount' => FinancialMoney::add($totals['amounts'][$currency]['amount'] ?? '0.00', FinancialMoney::normalize($group->amount)),
            ];
            ksort($totals['amounts']);
        }
    }

    private function receiptDetails(Builder $query): array
    {
        return $query->orderByDesc('r.recibido_at')->orderByDesc('r.id')
            ->select(['r.id', 'r.codigo', 'r.recibido_at', 'r.producto_despacho_id', 'r.producto_nombre_snapshot', 'r.peso_kg', 'r.origen_peso'])
            ->selectSub(ProductDispatchReception::dispatchCodeQuery('r'), 'dispatch_code')
            ->cursor()->map(static fn (object $row): array => [
                'date_time' => $row->recibido_at,
                'code' => $row->codigo,
                'barcode' => ProductReceptionBarcode::forId((int) $row->id),
                'dispatch_code' => $row->dispatch_code ?? null,
                'product_id' => (int) $row->producto_despacho_id,
                'product_name' => $row->producto_nombre_snapshot,
                'weight_kg' => bcadd((string) $row->peso_kg, '0', 3),
                'weight_source' => $row->origen_peso,
            ])->all();
    }

    private function dispatchDetails(Builder $query, string $timezone): array
    {
        return $query->orderByDesc('t.registrado_at')->orderByDesc('t.id')->orderBy('w.numero')
            ->select([
                't.registrado_at', 't.codigo', 't.referencia_camion', 't.cliente_nombre_snapshot', 't.moneda',
                'w.producto_despacho_id', 'w.producto_nombre_snapshot', 'w.recepcion_id', 'w.peso_neto_kg', 'w.importe',
            ])->cursor()->map(static fn (object $row): array => [
                'date_time' => CarbonImmutable::parse($row->registrado_at, config('app.timezone'))->setTimezone($timezone)->toDateTimeString(),
                'code' => $row->codigo,
                'truck_reference' => $row->referencia_camion,
                'client' => $row->cliente_nombre_snapshot,
                'barcode' => $row->recepcion_id ? ProductReceptionBarcode::forId((int) $row->recepcion_id) : null,
                'product_id' => (int) $row->producto_despacho_id,
                'product_name' => $row->producto_nombre_snapshot,
                'weight_kg' => bcadd((string) $row->peso_neto_kg, '0', 3),
                'currency' => strtoupper($row->moneda),
                'amount' => FinancialMoney::normalize($row->importe),
            ])->all();
    }
}
