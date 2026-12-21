<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Operation\StoreDispatchTicketRequest;
use App\Models\TicketDespacho;
use App\Models\TipoPollo;
use App\Services\DispatchTicketIntegrity;
use App\Services\DispatchTicketService;
use App\Services\OperationContextService;
use App\Services\TicketMessageService;
use App\Services\TicketTitleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DispatchTicketController extends Controller
{
    public function __construct(
        private readonly OperationContextService $context,
        private readonly DispatchTicketService $tickets,
        private readonly TicketMessageService $ticketMessages,
        private readonly TicketTitleService $ticketTitles,
    ) {}

    public function store(StoreDispatchTicketRequest $request): JsonResponse
    {
        $branch = $this->context->branch($request);
        $companyId = $this->context->companyId($request);
        $actor = $this->context->actor($request, (int) $branch->id);
        $data = $request->validated();
        $result = DispatchTicketIntegrity::register(
            $companyId, $actor, $data['draft_id'],
            fn () => $this->tickets->register(
                $companyId, $branch, $actor, $data
            )
        );

        return response()->json([
            'message' => $result['already_registered']
                ? 'El ticket ya estaba registrado.'
                : 'Ticket y pesadas registrados correctamente.',
            'already_registered' => $result['already_registered'],
            'data' => $this->formatTicket(
                $result['ticket'],
                $this->ticketTitles->current($companyId),
                $this->ticketMessages->current($companyId)
            ),
        ], $result['already_registered'] ? 200 : 201);
    }

    public function printable(Request $request, int $ticket): JsonResponse
    {
        $data = $request->validate(['draft_id' => ['required', 'uuid']]);
        $branch = $this->context->branch($request);
        $companyId = $this->context->companyId($request);
        $station = 0;
        $saved = DispatchTicketIntegrity::printable(
            $companyId, (int) $branch->id, $this->context->actor($request, (int) $branch->id),
            $ticket, $data['draft_id'], $station
        );

        return response()->json(['data' => $this->formatTicket(
            $saved, $this->ticketTitles->current($companyId), $this->ticketMessages->current($companyId)
        )]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatTicket(
        TicketDespacho $ticket,
        string $ticketTitle,
        ?string $ticketMessage
    ): array {
        $turkey = $ticket->isMainWholesaleSale()
            ? $ticket->pesadas->firstWhere('tipoPollo.codigo', TipoPollo::TURKEY)
            : null;
        $turkeyPrice = $turkey
            ? $ticket->precios()->where('tipo_pollo_id', $turkey->tipo_pollo_id)->value('precio_kg')
            : null;

        return [
            'id' => $ticket->id,
            'draft_id' => $ticket->referencia_externa,
            'code' => $ticket->codigo,
            'operation_type' => $ticket->tipo_operacion,
            'status' => $ticket->estado,
            'operating_date' => $ticket->jornada->fecha_operativa?->format('Y-m-d'),
            'registered_at' => $ticket->cerrado_at?->toISOString(),
            'ticket_title' => $ticketTitle,
            'ticket_message' => $ticketMessage,
            'destination' => $ticket->clienteDestino
                ? [
                    'type' => 'CLIENTE',
                    'id' => $ticket->clienteDestino->id,
                    'name' => $ticket->clienteDestino->nombre_razon_social,
                    'internal_client' => (bool) $ticket->clienteDestino->es_cliente_interno,
                ]
                : [
                    'type' => 'ALMACEN',
                    'id' => $ticket->almacenDestino?->id,
                    'name' => $ticket->almacenDestino?->nombre,
                ],
            'delivery' => $ticket->vehiculoEntrega && $ticket->conductorEntrega
                ? [
                    'vehicle' => [
                        'id' => $ticket->vehiculoEntrega->id,
                        'plate' => $ticket->vehiculoEntrega->placa,
                    ],
                    'driver' => [
                        'id' => $ticket->conductorEntrega->id,
                        'name' => $ticket->conductorEntrega->nombre_completo,
                    ],
                ]
                : null,
            'weighing_count' => $ticket->pesadas->count(),
            'weighings' => $ticket->pesadas->sortBy('numero')
                ->map(fn ($weighing) => [
                    'id' => $weighing->id,
                    'number' => (int) $weighing->numero,
                    'chicken_type_code' => $weighing->tipoPollo->codigo,
                    'birds_per_cage' => (int) $weighing->aves_por_java,
                    'cage_count' => (int) $weighing->cantidad_javas,
                    'read_weight_kg' => (float) $weighing->peso_leido_kg,
                    'gross_weight_kg' => (float) $weighing->peso_bruto_kg,
                    'tare_weight_kg' => (float) $weighing->tara_total_kg,
                    'net_weight_kg' => (float) $weighing->peso_neto_kg,
                    ...($weighing->tipoPollo->codigo === TipoPollo::TURKEY && $turkeyPrice !== null ? [
                        'price_kg' => (float) $turkeyPrice,
                        'amount' => round((float) $weighing->peso_neto_kg * (float) $turkeyPrice, 2),
                    ] : []),
                    'chicken_condition' => $weighing->condicion_pollo,
                    'chicken_sex' => $weighing->sexo,
                ])
                ->values(),
        ];
    }
}
