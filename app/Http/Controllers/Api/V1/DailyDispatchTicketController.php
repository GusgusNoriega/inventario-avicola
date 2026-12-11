<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Balanza;
use App\Models\Pesada;
use App\Models\TicketDespacho;
use App\Services\OperationContextService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DailyDispatchTicketController extends Controller
{
    public function __construct(
        private readonly OperationContextService $context
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->summaryResponse($request, false);
    }

    public function printable(Request $request): JsonResponse
    {
        return $this->summaryResponse($request, true);
    }

    private function summaryResponse(Request $request, bool $includePrintRows): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'from_time' => ['nullable', 'date_format:H:i'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'to_time' => ['nullable', 'date_format:H:i'],
            'ticket' => ['nullable', 'string', 'max:40'],
            'include_voided' => ['nullable', 'boolean'],
            'retail_station' => ['nullable', 'integer', 'in:1,2'],
        ]);
        $retailStation = isset($filters['retail_station'])
            ? (int) $filters['retail_station']
            : null;
        $isAdministrator = $request->user()?->isAdministrator() === true;
        $includeVoided = $isAdministrator && (bool) ($filters['include_voided'] ?? false);
        $branch = $this->context->branch($request);
        $companyId = $this->context->companyId($request);
        $operatingDate = $filters['date']
            ?? $this->currentOperatingDate($companyId, $branch->zona_horaria);
        $cutoff = $this->cutoff($companyId);
        [$from, $to] = $this->resolveRange($filters, $operatingDate, $cutoff, $branch->zona_horaria);
        $usesTimeRange = collect(['from_date', 'from_time', 'to_date', 'to_time'])
            ->contains(fn (string $key): bool => filled($filters[$key] ?? null));
        $ticketSearch = trim($filters['ticket'] ?? '');

        $tickets = TicketDespacho::query()
            ->whereHas(
                'jornada',
                fn (Builder $query) => $query->where('sucursal_id', $branch->id)
                    ->when(! $usesTimeRange, fn (Builder $journey) => $journey->whereDate('fecha_operativa', $operatingDate))
            )
            ->whereHas(
                'pesadas',
                fn (Builder $query) => $query->when($usesTimeRange, fn ($records) => $this->applyRecordRange($records, $from, $to))
                    ->when(
                        ! $includeVoided,
                        fn (Builder $query) => $query->where('estado', Pesada::STATUS_ACTIVE)
                    )
            )
            ->when(
                ! $includeVoided,
                fn (Builder $query) => $query->where('estado', '!=', TicketDespacho::STATUS_VOIDED)
            )
            ->when(
                $ticketSearch !== '',
                fn (Builder $query) => $query->where('codigo', 'like', "%{$ticketSearch}%")
            )
            ->with([
                'jornada',
                'clienteDestino',
                'almacenDestino',
                'anuladoPor:id,nombre',
                ...($includePrintRows ? ['precios:id,ticket_id,tipo_pollo_id,precio_kg'] : []),
                'pesadas' => fn ($query) => $query->when($usesTimeRange, fn ($records) => $this->applyRecordRange($records, $from, $to))
                    ->orderBy('numero'),
                'pesadas.tipoPollo',
                'pesadas.tipoJava',
                'pesadas.tipoBandeja',
                'pesadas.ajustePesoMinorista',
                'pesadas.ajustePesoMayoristaDos',
                'pesadas.proveedorOrigen',
                'pesadas.almacenOrigen',
                'pesadas.vehiculo',
            ])
            ->orderByDesc('cerrado_at')
            ->orderByDesc('created_at')
            ->get();
        if ($retailStation !== null) {
            $tickets = $tickets
                ->filter(fn (TicketDespacho $ticket): bool => $ticket->canal === TicketDespacho::CHANNEL_RETAIL
                    && $this->retailStationFor($ticket) === $retailStation)
                ->values();
        }
        $effectiveTickets = $tickets
            ->reject(fn (TicketDespacho $ticket) => $ticket->estado === TicketDespacho::STATUS_VOIDED)
            ->values();
        $records = $effectiveTickets
            ->flatMap(fn (TicketDespacho $ticket) => $ticket->pesadas)
            ->filter(fn (Pesada $record) => $record->estado === Pesada::STATUS_ACTIVE)
            ->values();
        $byClient = $this->summarizeByClient($effectiveTickets, $includePrintRows);
        $summary = [
            ...$this->summarizeRecords($records, $effectiveTickets->count()),
            'by_operation' => $this->summarizeByOperation($effectiveTickets),
            'by_client' => $byClient,
        ];

        if ($includePrintRows) {
            $summary['print_totals'] = $this->summarizePrintTotals($byClient);
        }

        return response()->json([
            'data' => [
                'branch' => [
                    'id' => $branch->id,
                    'code' => $branch->codigo,
                    'name' => $branch->nombre,
                    'timezone' => $branch->zona_horaria,
                ],
                'operating_date' => $operatingDate,
                'range' => [
                    'from' => $from->toISOString(),
                    'to' => $to->toISOString(),
                    'from_date' => $from->format('Y-m-d'),
                    'from_time' => $from->format('H:i'),
                    'to_date' => $to->format('Y-m-d'),
                    'to_time' => $to->format('H:i'),
                    'cutoff_time' => substr($cutoff, 0, 5),
                    'mode' => $usesTimeRange ? 'time_range' : 'journey',
                ],
                'generated_at' => now($branch->zona_horaria)->toISOString(),
                'summary' => $summary,
                'tickets' => $tickets
                    ->map(fn (TicketDespacho $ticket) => $this->formatTicket($ticket, $isAdministrator))
                    ->values(),
                'access' => [
                    'is_administrator' => $isAdministrator,
                    'can_void_tickets' => $isAdministrator,
                    'can_view_voided_tickets' => $isAdministrator,
                ],
            ],
        ]);
    }

    private function currentOperatingDate(int $companyId, string $timezone): string
    {
        $cutoff = $this->cutoff($companyId);
        $now = CarbonImmutable::now($timezone);
        $cutoffAt = $now->startOfDay()->setTimeFromTimeString($cutoff);

        return $now->greaterThanOrEqualTo($cutoffAt)
            ? $now->addDay()->toDateString()
            : $now->toDateString();
    }

    private function cutoff(int $companyId): string
    {
        return (string) DB::table('empresas')
            ->where('id', $companyId)
            ->sharedLock()->value('hora_corte_operativo') ?: '21:00:00';
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function resolveRange(
        array $filters,
        string $operatingDate,
        string $cutoff,
        string $timezone
    ): array {
        $defaultTo = CarbonImmutable::createFromFormat('Y-m-d H:i:s', "{$operatingDate} 00:00:00", $timezone)
            ->setTimeFromTimeString($cutoff);
        $defaultFrom = $defaultTo->subDay();
        $fromDate = $filters['from_date'] ?? $defaultFrom->format('Y-m-d');
        $fromTime = $filters['from_time'] ?? $defaultFrom->format('H:i');
        $toDate = $filters['to_date'] ?? $defaultTo->format('Y-m-d');
        $toTime = $filters['to_time'] ?? $defaultTo->format('H:i');
        $from = $this->parseRangePoint($fromDate, $fromTime, $timezone);
        $to = $this->parseRangePoint($toDate, $toTime, $timezone);

        if (! $to->greaterThan($from)) {
            throw ValidationException::withMessages([
                'to_date' => 'La fecha y hora final debe ser posterior a la fecha y hora inicial.',
            ]);
        }

        return [$from, $to];
    }

    private function parseRangePoint(string $date, string $time, string $timezone): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', "{$date} {$time}:00", $timezone);
    }

    private function applyRecordRange($query, CarbonImmutable $from, CarbonImmutable $to)
    {
        return $query
            ->where('pesada_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('pesada_at', '<', $to->format('Y-m-d H:i:s'));
    }

    /**
     * @param  Collection<int, Pesada>  $records
     * @return array<string, mixed>
     */
    private function summarizeRecords(Collection $records, int $ticketCount): array
    {
        return [
            'tickets' => $ticketCount,
            'records' => $records->count(),
            'cages' => (int) $records->sum('cantidad_javas'),
            'trays' => (int) $records->sum('cantidad_bandejas'),
            'birds' => (int) $records->sum('cantidad_aves'),
            'gross_weight_kg' => round((float) $records->sum('peso_bruto_kg'), 3),
            'tare_weight_kg' => round((float) $records->sum('tara_total_kg'), 3),
            'net_weight_kg' => round((float) $records->sum('peso_neto_kg'), 3),
            'by_type' => $this->summarizeByType($records),
        ];
    }

    /**
     * @param  Collection<int, Pesada>  $records
     * @return list<array<string, mixed>>
     */
    private function summarizeByType(Collection $records): array
    {
        return $records
            ->groupBy(fn (Pesada $record) => (string) ($record->tipoPollo?->codigo ?? 'SIN_TIPO'))
            ->map(function (Collection $items): array {
                /** @var Pesada|null $first */
                $first = $items->first();

                return [
                    'chicken_type' => [
                        'code' => $first?->tipoPollo?->codigo,
                        'name' => $first?->tipoPollo?->nombre ?? 'Sin tipo registrado',
                    ],
                    'records' => $items->count(),
                    'cages' => (int) $items->sum('cantidad_javas'),
                    'trays' => (int) $items->sum('cantidad_bandejas'),
                    'birds' => (int) $items->sum('cantidad_aves'),
                    'gross_weight_kg' => round((float) $items->sum('peso_bruto_kg'), 3),
                    'tare_weight_kg' => round((float) $items->sum('tara_total_kg'), 3),
                    'net_weight_kg' => round((float) $items->sum('peso_neto_kg'), 3),
                ];
            })
            ->sortBy('chicken_type.name')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, TicketDespacho>  $tickets
     * @return list<array<string, mixed>>
     */
    private function summarizeByOperation(Collection $tickets): array
    {
        return collect([
            TicketDespacho::OPERATION_DISPATCH => 'Despachos',
            TicketDespacho::OPERATION_RETURN => 'Devoluciones',
        ])->map(function (string $label, string $operationType) use ($tickets): array {
            $operationTickets = $tickets
                ->filter(fn (TicketDespacho $ticket) => $ticket->tipo_operacion === $operationType)
                ->values();
            $records = $operationTickets
                ->flatMap(fn (TicketDespacho $ticket) => $ticket->pesadas)
                ->filter(fn (Pesada $record) => $record->estado === Pesada::STATUS_ACTIVE)
                ->values();

            return [
                'operation_type' => $operationType,
                'label' => $label,
                ...$this->summarizeRecords($records, $operationTickets->count()),
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, TicketDespacho>  $tickets
     * @return list<array<string, mixed>>
     */
    private function summarizeByClient(Collection $tickets, bool $includePrintRows = false): array
    {
        return $tickets
            ->filter(fn (TicketDespacho $ticket): bool => $ticket->cliente_destino_id !== null
                || $this->isAnonymousRetailDispatch($ticket))
            ->groupBy(function (TicketDespacho $ticket): string {
                if ($ticket->cliente_destino_id !== null) {
                    return 'CLIENT:'.$ticket->cliente_destino_id;
                }

                $station = $this->retailStationFor($ticket);

                return 'RETAIL_MODULE:'.($station ?? 'UNKNOWN');
            })
            ->map(function (Collection $clientTickets) use ($includePrintRows): array {
                /** @var TicketDespacho $firstTicket */
                $firstTicket = $clientTickets->first();
                $isRetailModule = $firstTicket->cliente_destino_id === null;
                $retailStation = $isRetailModule
                    ? $this->retailStationFor($firstTicket)
                    : null;
                $reportModule = $isRetailModule
                    ? $this->reportModuleName($retailStation)
                    : null;
                $dispatchTickets = $clientTickets
                    ->filter(fn (TicketDespacho $ticket) => $ticket->tipo_operacion === TicketDespacho::OPERATION_DISPATCH)
                    ->values();
                $returnTickets = $clientTickets
                    ->filter(fn (TicketDespacho $ticket) => $ticket->tipo_operacion === TicketDespacho::OPERATION_RETURN)
                    ->values();
                $dispatchRecords = $this->activeRecords($dispatchTickets);
                $returnRecords = $this->activeRecords($returnTickets);
                $allRecords = $dispatchRecords->concat($returnRecords);
                $dispatchNetWeight = (float) $dispatchRecords->sum('peso_neto_kg');
                $returnNetWeight = (float) $returnRecords->sum('peso_neto_kg');
                $summary = [
                    'group_type' => $isRetailModule ? 'RETAIL_MODULE' : 'CLIENT',
                    'retail_station' => $retailStation,
                    'report_module' => $reportModule,
                    'client' => [
                        'id' => $isRetailModule ? null : $firstTicket->clienteDestino?->id,
                        'name' => $reportModule
                            ?? $firstTicket->clienteDestino?->nombre_razon_social
                            ?? 'Cliente sin registrar',
                    ],
                    'chicken_types' => $allRecords
                        ->map(fn (Pesada $record) => [
                            'code' => $record->tipoPollo?->codigo,
                            'name' => $record->tipoPollo?->nombre ?? 'Sin tipo registrado',
                        ])
                        ->unique('code')
                        ->sortBy('name')
                        ->values()
                        ->all(),
                    'tickets' => $clientTickets->count(),
                    'dispatch_tickets' => $dispatchTickets->count(),
                    'return_tickets' => $returnTickets->count(),
                    'cages' => (int) $dispatchRecords->sum('cantidad_javas'),
                    'trays' => (int) $dispatchRecords->sum('cantidad_bandejas'),
                    'birds' => (int) $dispatchRecords->sum('cantidad_aves'),
                    'gross_weight_kg' => round((float) $dispatchRecords->sum('peso_bruto_kg'), 3),
                    'tare_weight_kg' => round((float) $dispatchRecords->sum('tara_total_kg'), 3),
                    'dispatch_net_weight_kg' => round($dispatchNetWeight, 3),
                    'return_net_weight_kg' => round($returnNetWeight, 3),
                    'net_weight_kg' => round($dispatchNetWeight - $returnNetWeight, 3),
                ];

                return $includePrintRows
                    ? [...$summary, 'print_rows' => $this->summarizeClientPrintRows($clientTickets)]
                    : $summary;
            })
            ->sortBy('client.name')
            ->values()
            ->all();
    }

    private function isAnonymousRetailDispatch(TicketDespacho $ticket): bool
    {
        return $ticket->canal === TicketDespacho::CHANNEL_RETAIL
            && $ticket->tipo_operacion === TicketDespacho::OPERATION_DISPATCH
            && $ticket->cliente_destino_id === null;
    }

    private function retailStationFor(TicketDespacho $ticket): ?int
    {
        $sourceStations = $ticket->pesadas
            ->map(fn (Pesada $record): ?int => match ($record->origen_peso) {
                Balanza::CODE_RETAIL_1 => 1,
                Balanza::CODE_RETAIL_2 => 2,
                default => null,
            })
            ->filter(fn (?int $station): bool => $station !== null)
            ->unique()
            ->values();

        if ($sourceStations->count() === 1) {
            return (int) $sourceStations->first();
        }

        if ($sourceStations->count() > 1) {
            return null;
        }

        $adjustmentStations = $ticket->pesadas
            ->map(fn (Pesada $record): ?int => $record->ajustePesoMinorista?->estacion)
            ->filter(fn (?int $station): bool => in_array($station, [1, 2], true))
            ->unique()
            ->values();

        if ($adjustmentStations->count() === 1) {
            return (int) $adjustmentStations->first();
        }

        if ($adjustmentStations->count() > 1) {
            return null;
        }

        return 1;
    }

    private function reportModuleName(?int $station): string
    {
        return match ($station) {
            1 => 'Módulo 2',
            2 => 'Módulo 3',
            default => 'Módulo sin identificar',
        };
    }

    /**
     * @param  Collection<int, TicketDespacho>  $tickets
     * @return list<array<string, mixed>>
     */
    private function summarizeClientPrintRows(Collection $tickets): array
    {
        return $tickets
            ->flatMap(function (TicketDespacho $ticket): Collection {
                $ticketPrices = $ticket->precios->keyBy('tipo_pollo_id');
                $isReturn = $ticket->tipo_operacion === TicketDespacho::OPERATION_RETURN;

                return $ticket->pesadas
                    ->filter(fn (Pesada $record) => $record->estado === Pesada::STATUS_ACTIVE)
                    ->map(function (Pesada $record) use ($ticketPrices, $isReturn): array {
                        $price = $ticketPrices->get($record->tipo_pollo_id);
                        $exactPriceKg = $price
                            ? bcadd((string) $price->precio_kg, '0', 4)
                            : null;

                        return [
                            'record' => $record,
                            'is_return' => $isReturn,
                            'price_kg' => $exactPriceKg,
                        ];
                    });
            })
            ->groupBy(function (array $item): string {
                /** @var Pesada $record */
                $record = $item['record'];

                return (string) $record->tipo_pollo_id.'|'.($item['price_kg'] ?? 'SIN_PRECIO');
            })
            ->map(function (Collection $items): array {
                /** @var array{record: Pesada, is_return: bool, price_kg: ?string} $first */
                $first = $items->first();
                $record = $first['record'];
                $priceKg = $first['price_kg'];
                $dispatchRecords = $items
                    ->reject(fn (array $item): bool => $item['is_return'])
                    ->pluck('record')
                    ->values();
                $returnRecords = $items
                    ->filter(fn (array $item): bool => $item['is_return'])
                    ->pluck('record')
                    ->values();
                $dispatchNetWeight = (float) $dispatchRecords->sum('peso_neto_kg');
                $returnNetWeight = (float) $returnRecords->sum('peso_neto_kg');
                $amount = $priceKg === null
                    ? null
                    : $items->reduce(function (string $sum, array $item): string {
                        /** @var Pesada $itemRecord */
                        $itemRecord = $item['record'];
                        $lineAmount = $this->moneyProduct(
                            (string) $itemRecord->peso_neto_kg,
                            (string) $item['price_kg']
                        );

                        return $item['is_return']
                            ? bcsub($sum, $lineAmount, 2)
                            : bcadd($sum, $lineAmount, 2);
                    }, '0.00');

                return [
                    'chicken_type' => [
                        'code' => $record->tipoPollo?->codigo,
                        'name' => $record->tipoPollo?->nombre ?? 'Sin tipo registrado',
                    ],
                    'cages' => (int) $dispatchRecords->sum('cantidad_javas'),
                    'trays' => (int) $dispatchRecords->sum('cantidad_bandejas'),
                    'birds' => (int) $dispatchRecords->sum('cantidad_aves'),
                    'gross_weight_kg' => round((float) $dispatchRecords->sum('peso_bruto_kg'), 3),
                    'tare_weight_kg' => round((float) $dispatchRecords->sum('tara_total_kg'), 3),
                    'dispatch_net_weight_kg' => round($dispatchNetWeight, 3),
                    'return_net_weight_kg' => round($returnNetWeight, 3),
                    'net_weight_kg' => round($dispatchNetWeight - $returnNetWeight, 3),
                    'price_kg' => $priceKg,
                    'amount' => $amount,
                ];
            })
            ->sort(function (array $left, array $right): int {
                $typeComparison = strnatcasecmp(
                    $left['chicken_type']['name'],
                    $right['chicken_type']['name']
                );

                if ($typeComparison !== 0) {
                    return $typeComparison;
                }

                if ($left['price_kg'] === null || $right['price_kg'] === null) {
                    return $left['price_kg'] === $right['price_kg']
                        ? 0
                        : ($left['price_kg'] === null ? 1 : -1);
                }

                return bccomp($left['price_kg'], $right['price_kg'], 4);
            })
            ->values()
            ->all();
    }

    private function moneyProduct(string $quantity, string $unitPrice): string
    {
        return bcadd(bcmul($quantity, $unitPrice, 6), '0.005', 2);
    }

    /**
     * @param  list<array<string, mixed>>  $clientSummaries
     * @return array<string, int|float|string|bool|null>
     */
    private function summarizePrintTotals(array $clientSummaries): array
    {
        $rows = collect($clientSummaries)
            ->flatMap(fn (array $summary): array => is_array($summary['print_rows'] ?? null)
                ? $summary['print_rows']
                : [])
            ->values();
        $amountComplete = $rows->every(
            fn (array $row): bool => array_key_exists('amount', $row) && $row['amount'] !== null
        );
        $amount = $amountComplete
            ? $rows->reduce(
                fn (string $sum, array $row): string => bcadd($sum, (string) $row['amount'], 2),
                '0.00'
            )
            : null;

        return [
            'cages' => (int) $rows->sum('cages'),
            'trays' => (int) $rows->sum('trays'),
            'birds' => (int) $rows->sum('birds'),
            'gross_weight_kg' => $this->sumPrintDecimal($rows, 'gross_weight_kg'),
            'tare_weight_kg' => $this->sumPrintDecimal($rows, 'tare_weight_kg'),
            'return_net_weight_kg' => $this->sumPrintDecimal($rows, 'return_net_weight_kg'),
            'net_weight_kg' => $this->sumPrintDecimal($rows, 'net_weight_kg'),
            'amount' => $amount,
            'amount_complete' => $amountComplete,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function sumPrintDecimal(Collection $rows, string $field): float
    {
        $total = $rows->reduce(
            fn (string $sum, array $row): string => bcadd($sum, (string) ($row[$field] ?? 0), 3),
            '0.000'
        );

        return round((float) $total, 3);
    }

    /**
     * @param  Collection<int, TicketDespacho>  $tickets
     * @return Collection<int, Pesada>
     */
    private function activeRecords(Collection $tickets): Collection
    {
        return $tickets
            ->flatMap(fn (TicketDespacho $ticket) => $ticket->pesadas)
            ->filter(fn (Pesada $record) => $record->estado === Pesada::STATUS_ACTIVE)
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatTicket(TicketDespacho $ticket, bool $isAdministrator = false): array
    {
        $activeRecords = $ticket->pesadas
            ->filter(fn (Pesada $record) => $record->estado === Pesada::STATUS_ACTIVE)
            ->values();
        $historicalRecords = $ticket->pesadas->values();

        return [
            'id' => $ticket->id,
            'code' => $ticket->codigo,
            'operating_date' => $ticket->jornada->fecha_operativa?->format('Y-m-d'),
            'channel' => $ticket->canal,
            'source_module' => $ticket->modulo_origen,
            'operation_type' => $ticket->tipo_operacion,
            'status' => $ticket->estado,
            'created_at' => $ticket->created_at?->toISOString(),
            'closed_at' => $ticket->cerrado_at?->toISOString(),
            'voided_at' => $ticket->anulado_at?->toISOString(),
            'void_reason' => $ticket->motivo_anulacion,
            'voided_by' => $ticket->anuladoPor
                ? [
                    'id' => (int) $ticket->anuladoPor->id,
                    'name' => $ticket->anuladoPor->nombre,
                ]
                : null,
            'can_void' => $isAdministrator
                && $ticket->estado === TicketDespacho::STATUS_CLOSED,
            'destination' => $this->formatDestination($ticket),
            'summary' => $this->summarizeRecords($activeRecords, 1),
            'historical_summary' => $this->summarizeRecords($historicalRecords, 1),
            'records' => $ticket->pesadas
                ->map(fn (Pesada $record) => $this->formatRecord($record, $ticket))
                ->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRecord(Pesada $record, TicketDespacho $ticket): array
    {
        return [
            'id' => $record->id,
            'number' => $record->numero,
            'chicken_type' => [
                'code' => $record->tipoPollo?->codigo,
                'name' => $record->tipoPollo?->nombre,
            ],
            'chicken_condition' => $record->condicion_pollo,
            'chicken_sex' => $record->sexo,
            'presentation' => $record->presentacion_pollo,
            'adjustment' => $ticket->modulo_origen === TicketDespacho::SOURCE_WHOLESALE_TWO
                && $ticket->tipo_operacion === TicketDespacho::OPERATION_DISPATCH
                ? ($record->ajustePesoMayoristaDos
                    ? [
                        'code' => $record->ajustePesoMayoristaDos->codigo,
                        'name' => $record->ajustePesoMayoristaDos->nombre,
                        'additional_grams' => (int) $record->ajuste_peso_mayorista_2_gramos,
                        'total_grams' => (int) $record->ajuste_peso_mayorista_2_gramos
                            * (int) $record->cantidad_aves,
                        'total_weight_kg' => round(
                            ((int) $record->ajuste_peso_mayorista_2_gramos
                                * (int) $record->cantidad_aves) / 1000,
                            3
                        ),
                    ]
                    : null)
                : ($record->ajustePesoMinorista
                    ? [
                        'code' => $record->ajustePesoMinorista->codigo,
                        'name' => $record->ajustePesoMinorista->nombre,
                        'additional_grams' => (int) $record->ajuste_peso_gramos,
                    ]
                    : null),
            'cage_type' => [
                'code' => $record->tipoJava?->codigo,
                'name' => $record->tipoJava?->nombre,
                'weight_kg' => $record->tipoJava ? (float) $record->tipoJava->peso_kg : null,
            ],
            'tray_type' => [
                'code' => $record->tipoBandeja?->codigo,
                'name' => $record->tipoBandeja?->nombre,
                'weight_kg' => $record->tipoBandeja ? (float) $record->tipoBandeja->peso_kg : null,
            ],
            'origin' => $this->formatOrigin($record, $ticket),
            'plate' => $record->placa_snapshot ?: $record->vehiculo?->placa,
            'weight_source' => $record->origen_peso,
            'birds_per_cage' => (int) $record->aves_por_java,
            'cages' => (int) $record->cantidad_javas,
            'birds_per_tray' => (int) $record->aves_por_bandeja,
            'trays' => (int) $record->cantidad_bandejas,
            'birds' => (int) $record->cantidad_aves,
            'read_weight_kg' => (float) $record->peso_leido_kg,
            'gross_weight_kg' => (float) $record->peso_bruto_kg,
            'tare_weight_kg' => (float) $record->tara_total_kg,
            'net_weight_kg' => (float) $record->peso_neto_kg,
            'weighed_at' => $record->pesada_at?->toISOString(),
            'status' => $record->estado,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDestination(TicketDespacho $ticket): array
    {
        if ($ticket->clienteDestino) {
            return [
                'type' => 'CLIENTE',
                'id' => $ticket->clienteDestino->id,
                'name' => $ticket->clienteDestino->nombre_razon_social,
            ];
        }

        return [
            'type' => 'ALMACEN',
            'id' => $ticket->almacenDestino?->id,
            'name' => $ticket->almacenDestino?->nombre ?? 'Sin destino registrado',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrigin(Pesada $record, TicketDespacho $ticket): array
    {
        if ($ticket->tipo_operacion === TicketDespacho::OPERATION_RETURN) {
            return [
                'type' => 'DEVOLUCION',
                'id' => null,
                'name' => 'Devolucion de cliente',
            ];
        }

        if ($record->proveedorOrigen) {
            return [
                'type' => 'PROVEEDOR',
                'id' => $record->proveedorOrigen->id,
                'name' => $record->proveedorOrigen->nombre_razon_social,
            ];
        }

        if ($record->almacenOrigen) {
            return [
                'type' => 'ALMACEN',
                'id' => $record->almacenOrigen->id,
                'name' => $record->almacenOrigen->nombre,
            ];
        }

        return [
            'type' => 'SIN_ORIGEN',
            'id' => null,
            'name' => 'Sin origen registrado',
        ];
    }
}
