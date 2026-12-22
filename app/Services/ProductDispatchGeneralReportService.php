<?php

namespace App\Services;

use App\Models\TicketDespachoProducto;
use App\Services\Concerns\AggregatesProductDispatchWeighings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ProductDispatchGeneralReportService
{
    use AggregatesProductDispatchWeighings;

    public function __construct(private readonly DispatchProductCatalogService $catalog) {}

    /**
     * @param  object{id: int, nombre: string, codigo: string, zona_horaria: string}  $branch
     * @return array<string, mixed>
     */
    public function report(
        int $companyId,
        object $branch,
        string $from,
        string $to,
        ?int $filterProductId = null,
        ?int $clientId = null,
    ): array {
        $client = $this->catalog->reportClient($companyId, $branch->id, TicketDespachoProducto::GENERAL_REPORT_STATIONS, $clientId);
        $timezone = (string) ($branch->zona_horaria ?: config('app.timezone'));
        $storageTimezone = (string) config('app.timezone');
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $from, $timezone)
            ->startOfDay()->setTimezone($storageTimezone);
        $end = CarbonImmutable::createFromFormat('!Y-m-d', $to, $timezone)
            ->addDay()->startOfDay()->setTimezone($storageTimezone);

        // Historical snapshots remain authoritative after a catalog rename or retirement.
        $rows = DB::table('tickets_despacho_productos as tickets')
            ->join('pesadas_despacho_productos as weighings', 'weighings.ticket_despacho_producto_id', '=', 'tickets.id')
            ->where('tickets.empresa_id', $companyId)
            ->where('tickets.sucursal_id', (int) $branch->id)
            ->whereIn('tickets.puesto', TicketDespachoProducto::GENERAL_REPORT_STATIONS)
            ->where('tickets.estado', TicketDespachoProducto::STATUS_REGISTERED)
            ->when($clientId, fn ($query) => $query->where('tickets.cliente_id', $clientId))
            ->when($filterProductId, fn ($query) => $query->where('weighings.producto_despacho_id', $filterProductId))
            ->where('tickets.registrado_at', '>=', $start)
            ->where('tickets.registrado_at', '<', $end)
            ->orderBy('tickets.registrado_at')
            ->orderBy('tickets.id')
            ->orderBy('weighings.numero')
            ->select([
                'tickets.id as ticket_id', 'tickets.registrado_at', 'tickets.moneda',
                'weighings.producto_despacho_id', 'weighings.producto_nombre_snapshot',
                'weighings.variacion_producto_despacho_id', 'weighings.variacion_nombre_snapshot',
                'weighings.cantidad', 'weighings.peso_leido_kg', 'weighings.merma_total_gramos',
                'weighings.tara_gramos', 'weighings.peso_neto_kg', 'weighings.importe',
            ])->cursor();

        $days = [];
        $summary = $this->emptyTotals();
        $allProducts = [];
        $allTickets = [];

        foreach ($rows as $row) {
            $date = CarbonImmutable::parse($row->registrado_at, $storageTimezone)
                ->setTimezone($timezone)->toDateString();
            [$productKey, $product] = $this->weighingProduct($row);

            if (! isset($days[$date])) {
                $days[$date] = [
                    'date' => $date,
                    ...$this->emptyTotals(),
                    'products' => [],
                    '_tickets' => [],
                ];
            }
            if (! isset($days[$date]['products'][$productKey])) {
                $days[$date]['products'][$productKey] = [
                    ...$product,
                    ...$this->emptyTotals(),
                ];
            }

            $this->addWeighing($days[$date]['products'][$productKey], $row);
            $this->addWeighing($days[$date], $row);
            $this->addWeighing($summary, $row);
            $days[$date]['_tickets'][(int) $row->ticket_id] = true;
            $allTickets[(int) $row->ticket_id] = true;
            $allProducts[$productKey] = true;
        }

        ksort($days);
        foreach ($days as &$day) {
            $day['product_count'] = count($day['products']);
            $day['ticket_count'] = count($day['_tickets']);
            unset($day['_tickets']);
            $day['amounts'] = $this->amounts($day['amounts']);
            foreach ($day['products'] as &$product) {
                $product['amounts'] = $this->amounts($product['amounts']);
            }
            unset($product);
            $day['products'] = array_values($day['products']);
            usort($day['products'], static function (array $left, array $right): int {
                return strnatcasecmp($left['display_name'], $right['display_name'])
                    ?: ($left['product_id'] <=> $right['product_id'])
                    ?: ($left['variation_id'] <=> $right['variation_id']);
            });
        }
        unset($day);

        $summary['day_count'] = count($days);
        $summary['product_count'] = count($allProducts);
        $summary['ticket_count'] = count($allTickets);
        $summary['amounts'] = $this->amounts($summary['amounts']);
        $now = CarbonImmutable::now($timezone);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'product_id' => $filterProductId,
            'client_id' => $clientId,
            'client' => $client,
            'today' => $now->toDateString(),
            'branch' => [
                'id' => (int) $branch->id,
                'name' => (string) $branch->nombre,
                'code' => (string) $branch->codigo,
                'timezone' => $timezone,
            ],
            'generated_at' => $now->toIso8601String(),
            'summary' => $summary,
            'days' => array_values($days),
        ];
    }
}
