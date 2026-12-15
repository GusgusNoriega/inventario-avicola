<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductDispatch\StoreProductDispatchReceptionRequest;
use App\Models\Balanza;
use App\Models\ProductDispatchReception;
use App\Models\ProductoDespacho;
use App\Services\OperationContextService;
use App\Services\ScaleReadingService;
use App\Support\ProductReceptionBarcode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductDispatchReceptionController extends Controller
{
    public function __construct(
        private readonly OperationContextService $context,
        private readonly ScaleReadingService $scaleReadings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $tickets = ProductDispatchReception::query()
            ->where('empresa_id', $companyId)
            ->where('sucursal_id', $branch->id)
            ->orderByDesc('recibido_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => [
                'tickets' => $tickets->map(fn (ProductDispatchReception $ticket): array => $this->ticketData($ticket)),
            ],
        ]);
    }

    public function showByBarcode(Request $request, string $barcode): JsonResponse
    {
        $ticketId = ProductReceptionBarcode::ticketId($barcode);
        if ($ticketId === null) {
            return response()->json([
                'message' => 'El código no es una etiqueta de recepción válida.',
            ], 422);
        }

        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $ticket = ProductDispatchReception::query()
            ->where('empresa_id', $companyId)
            ->where('sucursal_id', $branch->id)
            ->find($ticketId);

        if (! $ticket) {
            return response()->json([
                'message' => 'No se encontró una pesada con ese código en esta sucursal.',
            ], 404);
        }

        return response()->json([
            'data' => [
                'ticket' => $this->ticketData($ticket),
            ],
        ]);
    }

    public function store(StoreProductDispatchReceptionRequest $request): JsonResponse
    {
        $data = $request->validated();
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $actor = $this->context->actor($request, (int) $branch->id);

        $result = DB::transaction(function () use ($data, $companyId, $branch, $actor): array {
            $existing = ProductDispatchReception::query()
                ->where('empresa_id', $companyId)
                ->where('referencia_externa', $data['reference_id'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ((int) $existing->sucursal_id !== (int) $branch->id) {
                    abort(409, 'Este identificador ya pertenece a otra sucursal.');
                }

                if ((int) $existing->producto_despacho_id !== (int) $data['product_id']
                    || (float) $existing->peso_kg !== (float) $data['weight_kg']
                    || $existing->origen_peso !== $data['weight_source']) {
                    abort(409, 'Esta recepción ya se guardó con otros datos. Actualiza la vista antes de continuar.');
                }

                return ['ticket' => $existing, 'already_registered' => true];
            }

            $product = ProductoDespacho::query()
                ->where('empresa_id', $companyId)
                ->where('estado', ProductoDespacho::STATUS_ACTIVE)
                ->lockForUpdate()
                ->find((int) $data['product_id']);

            if (! $product) {
                throw ValidationException::withMessages([
                    'product_id' => 'El producto seleccionado ya no está disponible. Actualiza el catálogo.',
                ]);
            }

            $receivedAt = CarbonImmutable::now((string) $branch->zona_horaria);
            $scaleReading = $this->scaleReadings->record(
                (int) $branch->id,
                $actor,
                [
                    'weight_source' => $data['weight_source'],
                    'read_weight_kg' => $data['weight_kg'],
                    'scale_reading' => $data['scale_reading'] ?? null,
                ],
                $receivedAt,
                'scale_reading',
            );

            $ticket = ProductDispatchReception::query()->create([
                'empresa_id' => $companyId,
                'sucursal_id' => $branch->id,
                'referencia_externa' => $data['reference_id'],
                'producto_despacho_id' => $product->id,
                'lectura_balanza_id' => $scaleReading?->id,
                'producto_nombre_snapshot' => $product->nombre,
                'peso_kg' => round((float) $data['weight_kg'], 3),
                'origen_peso' => $data['weight_source'],
                'recibido_at' => $receivedAt,
                'created_by' => $actor->id,
            ]);
            $ticket->codigo = sprintf('REC-%08d', $ticket->id);
            $ticket->save();

            return ['ticket' => $ticket->fresh(), 'already_registered' => false];
        }, 3);

        return response()->json([
            'data' => [
                'ticket' => $this->ticketData($result['ticket']),
                'already_registered' => $result['already_registered'],
            ],
        ], $result['already_registered'] ? 200 : 201);
    }

    /** @return array<string, mixed> */
    private function ticketData(ProductDispatchReception $ticket): array
    {
        $receivedAt = $ticket->recibido_at instanceof CarbonImmutable
            ? $ticket->recibido_at
            : CarbonImmutable::instance($ticket->recibido_at);

        return [
            'id' => (int) $ticket->id,
            'code' => (string) $ticket->codigo,
            'barcode_value' => ProductReceptionBarcode::forId((int) $ticket->id),
            'product_id' => (int) $ticket->producto_despacho_id,
            'product_name' => $ticket->producto_nombre_snapshot,
            'weight_kg' => (string) $ticket->peso_kg,
            'weight_source' => $ticket->origen_peso,
            'received_at' => $receivedAt->toISOString(),
        ];
    }
}
