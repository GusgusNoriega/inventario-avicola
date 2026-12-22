<?php

namespace App\Services;

use App\Models\ProductoDespacho;
use App\Models\TicketDespachoProducto;
use App\Services\Concerns\AggregatesProductDispatchWeighings;
use App\Support\FinancialMoney;
use App\Support\WhatsAppPhone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ProductDispatchQuickReportService
{
    use AggregatesProductDispatchWeighings;

    public const STATIONS = [
        1 => 'Despacho de productos 1',
        2 => 'Despacho de productos 2',
        TicketDespachoProducto::TRUCK_STATION => 'Despacho de camiones',
    ];

    public function __construct(private readonly ProductDispatchReportPdf $pdf) {}

    public function clients(object $branch, array $filters): LengthAwarePaginator
    {
        $tickets = $this->tickets($branch, $filters)
            ->select('t.cliente_id')->selectRaw('COUNT(*) as ticket_count')
            ->groupBy('t.cliente_id');

        return DB::table('terceros as c')
            ->joinSub($tickets, 'ventas', 'ventas.cliente_id', '=', 'c.id')
            ->where('c.empresa_id', $branch->empresa_id)
            ->when(filled($filters['buscar'] ?? null), function (Builder $query) use ($filters): void {
                $pattern = '%'.strtr($filters['buscar'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(fn (Builder $q) => $q
                    ->whereRaw("c.nombre_razon_social LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("c.numero_documento LIKE ? ESCAPE '!'", [$pattern]));
            })
            ->orderBy('c.nombre_razon_social')->orderBy('c.id')
            ->paginate(8, [
                'c.id', 'c.nombre_razon_social as name', 'c.numero_documento as document',
                'c.tipo_documento as document_type', 'c.telefono', 'c.es_cliente_interno',
                'c.estado', 'ventas.ticket_count',
            ])->through(function (object $client): object {
                $client->phone = WhatsAppPhone::international($client->telefono);

                return $client;
            })->appends(Arr::only($filters, ['station', 'date_from', 'date_to', 'buscar']));
    }

    public function report(object $branch, array $filters, int $clientId, ?int $through = null): ?array
    {
        $client = DB::table('terceros')->where('empresa_id', $branch->empresa_id)->where('id', $clientId)
            ->first(['nombre_razon_social', 'tipo_documento', 'numero_documento', 'telefono']);
        if (! $client) {
            return null;
        }

        $timezone = $branch->zona_horaria ?: config('app.timezone');
        $rows = $this->tickets($branch, $filters)
            ->where('t.cliente_id', $clientId)
            ->when($through !== null, fn (Builder $query) => $query->where('t.id', '<=', $through))
            ->join('pesadas_despacho_productos as w', 'w.ticket_despacho_producto_id', '=', 't.id')
            ->orderBy('t.registrado_at')->orderBy('t.id')->orderBy('w.numero')
            ->select([
                't.id as ticket_id', 't.registrado_at', 't.codigo', 't.moneda', 't.referencia_camion',
                'w.numero', 'w.producto_despacho_id', 'w.producto_nombre_snapshot',
                'w.variacion_producto_despacho_id', 'w.variacion_nombre_snapshot', 'w.cantidad',
                'w.peso_leido_kg', 'w.merma_total_gramos', 'w.tara_gramos', 'w.peso_neto_kg',
                'w.modo_precio_snapshot', 'w.precio_venta_snapshot', 'w.importe',
            ])->cursor();

        $summary = $this->emptyTotals() + ['ticket_count' => 0];
        $products = [];
        $details = [];
        $lastId = 0;
        $ticketId = null;
        foreach ($rows as $row) {
            if ($row->ticket_id !== $ticketId) {
                $ticketId = $row->ticket_id;
                $lastId = max($lastId, (int) $ticketId);
                $summary['ticket_count']++;
                $ticketTotal = '0.00';
                $time = CarbonImmutable::parse($row->registrado_at, config('app.timezone'))
                    ->setTimezone($timezone)->format('d/m/Y H:i');
            } else {
                // Mostrar el subtotal una sola vez, en la última línea del ticket.
                $details[array_key_last($details)]['ticket_total'] = null;
            }
            [$key, $product] = $this->weighingProduct($row);
            $products[$key] ??= $product + $this->emptyTotals();
            $this->addWeighing($products[$key], $row);
            $this->addWeighing($summary, $row);

            $ticketTotal = FinancialMoney::add($ticketTotal, FinancialMoney::normalize($row->importe));
            $details[] = [
                'ticket_id' => $ticketId, 'date_time' => $time, 'code' => $row->codigo,
                'truck_reference' => $row->referencia_camion, 'number' => $row->numero,
                'product_name' => $product['display_name'], 'quantity' => $row->cantidad,
                'weight_kg' => $row->peso_neto_kg, 'price' => $row->precio_venta_snapshot,
                'unit' => $row->modo_precio_snapshot === ProductoDespacho::PRICE_MODE_KG ? 'kg' : 'ud',
                'currency' => $row->moneda, 'amount' => $row->importe, 'ticket_total' => $ticketTotal,
            ];
        }
        if (! $details) {
            return null;
        }

        $summary['amounts'] = $this->amounts($summary['amounts']);
        foreach ($products as &$item) {
            $item['amounts'] = $this->amounts($item['amounts']);
        }
        unset($item);
        usort($products, static fn (array $a, array $b): int => strnatcasecmp($a['display_name'], $b['display_name']));

        $report = [
            'section' => 'quick_dispatch',
            'period' => ['from' => $filters['date_from'], 'to' => $filters['date_to']],
            'station' => (int) $filters['station'],
            'station_name' => self::STATIONS[$filters['station']],
            'branch' => ['id' => (int) $branch->id, 'name' => $branch->nombre, 'timezone' => $timezone],
            'client_id' => $clientId,
            'client' => [
                'name' => $client->nombre_razon_social, 'document_type' => $client->tipo_documento,
                'document' => $client->numero_documento, 'phone' => WhatsAppPhone::international($client->telefono),
            ],
            'last_ticket_id' => $lastId,
            'summary' => $summary, 'products' => $products, 'details' => $details,
        ];
        // La generación en otra hora no cambia el contenido autorizado para el enlace.
        $report['version'] = hash('sha256', json_encode($report, JSON_THROW_ON_ERROR));
        $report['generated_at'] = CarbonImmutable::now($timezone)->toIso8601String();

        return $report;
    }

    public function pdf(int $companyId, array $report, bool $preview = false): Response
    {
        return $this->pdf->render(
            $companyId, $report, 'reports.product-dispatch-quick',
            'Resumen de despachos', 'despachos-'.$report['station'], $preview,
        );
    }

    private function tickets(object $branch, array $filters): Builder
    {
        $zone = $branch->zona_horaria ?: config('app.timezone');
        $from = CarbonImmutable::createFromFormat('!Y-m-d', $filters['date_from'], $zone);
        $until = CarbonImmutable::createFromFormat('!Y-m-d', $filters['date_to'], $zone)->addDay();

        return DB::table('tickets_despacho_productos as t')
            ->where('t.empresa_id', $branch->empresa_id)
            ->where('t.sucursal_id', $branch->id)
            ->where('t.puesto', $filters['station'])
            ->where('t.estado', TicketDespachoProducto::STATUS_REGISTERED)
            ->where('t.tipo_cliente', TicketDespachoProducto::CUSTOMER_REGISTERED)
            ->whereNotNull('t.cliente_id')
            ->where('t.registrado_at', '>=', $from->setTimezone(config('app.timezone')))
            ->where('t.registrado_at', '<', $until->setTimezone(config('app.timezone')));
    }
}
