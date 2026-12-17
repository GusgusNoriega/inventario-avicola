<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductDispatch\DeleteProductDispatchTicketRequest;
use App\Http\Requests\ProductDispatch\ListProductDispatchTicketsRequest;
use App\Http\Requests\ProductDispatch\StoreProductDispatchTicketRequest;
use App\Http\Requests\ProductDispatch\StoreProductDispatchTruckTicketRequest;
use App\Http\Requests\ProductDispatch\UpdateProductDispatchConfigurationRequest;
use App\Http\Requests\ProductDispatch\UpdateProductDispatchCustomerDisplayImageRequest;
use App\Http\Requests\ProductDispatch\UpdateProductDispatchTicketPricesRequest;
use App\Http\Requests\ProductDispatch\UpdateProductDispatchTicketRequest;
use App\Models\Balanza;
use App\Models\ProductoDespacho;
use App\Models\Tercero;
use App\Models\TerceroRole;
use App\Models\TicketDespachoProducto;
use App\Models\VariacionProductoDespacho;
use App\Services\OperationContextService;
use App\Services\ProductDispatchConfigurationService;
use App\Services\ProductDispatchOperationService;
use App\Services\ProductDispatchTruckService;
use App\Services\TicketMessageService;
use App\Support\ProductReceptionBarcode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductDispatchOperationController extends Controller
{
    public function __construct(
        private readonly OperationContextService $context,
        private readonly ProductDispatchConfigurationService $configuration,
        private readonly ProductDispatchOperationService $dispatches,
        private readonly ProductDispatchTruckService $truckDispatches,
        private readonly TicketMessageService $ticketMessages,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $clients = Tercero::query()
            ->where('empresa_id', $companyId)
            ->where('estado', Tercero::STATUS_ACTIVE)
            ->conRol(TerceroRole::CLIENT)
            ->orderBy('nombre_razon_social')
            ->get([
                'id',
                'tipo_documento',
                'numero_documento',
                'nombre_razon_social',
                'telefono',
            ]);
        $products = ProductoDespacho::query()
            ->where('empresa_id', $companyId)
            ->where('estado', ProductoDespacho::STATUS_ACTIVE)
            ->with(['variaciones' => fn ($query) => $query
                ->where('estado', VariacionProductoDespacho::STATUS_ACTIVE)
                ->orderBy('orden')
                ->orderBy('nombre')])
            ->orderBy('nombre')
            ->get();
        $scaleCodes = Balanza::productDispatchCodes((int) $request->route('product_station', 1));
        $branchScales = Balanza::query()
            ->where('sucursal_id', $branch->id)
            ->whereIn('codigo', $scaleCodes)
            ->get()->keyBy('codigo');
        $scales = array_map(static function (string $code) use ($branchScales): array {
            $scale = $branchScales->get($code);

            return [
                'code' => $code,
                'name' => $scale?->nombre ?? Balanza::logicalName($code),
                'connection_mode' => $scale?->modo_conexion ?? 'SERIAL',
                'device' => $scale?->dispositivo,
                'configuration' => [
                    'baudRate' => 9600,
                    'dataBits' => 8,
                    'stopBits' => 1,
                    'parity' => 'none',
                    'flowControl' => 'none',
                    ...(is_array($scale?->configuracion) ? $scale->configuracion : []),
                ],
            ];
        }, $scaleCodes);
        $dispatchConfiguration = $this->configuration->configuration(
            $companyId,
            (int) $branch->id,
        );
        $formattedProducts = $products->map(fn (ProductoDespacho $product): array => [
            'id' => (int) $product->id,
            'name' => $product->nombre,
            'description' => $product->descripcion,
            'price_mode' => $product->modo_precio,
            'price' => round((float) $product->precio_venta, 4, PHP_ROUND_HALF_UP),
            'waste_grams_per_unit' => (int) $product->merma_gramos_unidad,
            'image_url' => $this->productImageUrl($product),
            'variations' => $product->variaciones
                ->map(fn (VariacionProductoDespacho $variation): array => [
                    'id' => (int) $variation->id,
                    'name' => $variation->nombre,
                    'price_mode' => $variation->modo_precio,
                    'price' => round((float) $variation->precio_venta, 4, PHP_ROUND_HALF_UP),
                    'waste_grams_per_unit' => (int) $variation->merma_gramos_unidad,
                    'image_url' => $this->variationImageUrl($variation),
                    'order' => (int) $variation->orden,
                ])->values(),
        ])->values();
        $productsById = $formattedProducts->keyBy('id');
        $quickProducts = collect($dispatchConfiguration['quick_product_ids'])
            ->map(fn (int $productId): ?array => $productsById->get($productId))
            ->filter()
            ->values();

        return response()->json([
            'data' => [
                'product_ticket_title' => $dispatchConfiguration['product_ticket_title'],
                'ticket_title' => $dispatchConfiguration['product_ticket_title'],
                'ticket_message' => $this->ticketMessages->current($companyId),
                'currency' => (string) (DB::table('empresas')->where('id', $companyId)->value('moneda') ?: 'PEN'),
                'waste_presets' => $dispatchConfiguration['waste_presets'],
                'quick_product_ids' => $dispatchConfiguration['quick_product_ids'],
                'quick_products' => $quickProducts,
                'quick_products_configured' => $dispatchConfiguration['quick_products_configured'],
                'reception_quick_product_ids' => $dispatchConfiguration['reception_quick_product_ids'],
                'reception_quick_products_configured' => $dispatchConfiguration['reception_quick_products_configured'],
                'reception_sticker' => $dispatchConfiguration['reception_sticker'],
                'customer_display_title' => $dispatchConfiguration['customer_display_title'],
                'customer_display_image_url' => (int) $request->route('product_station', 1) === 2
                    ? $dispatchConfiguration['customer_display_image_url']
                    : null,
                'branch' => [
                    'id' => (int) $branch->id,
                    'name' => $branch->nombre,
                    'timezone' => $branch->zona_horaria,
                ],
                'public_customer' => [
                    'type' => TicketDespachoProducto::CUSTOMER_PUBLIC,
                    'name' => TicketDespachoProducto::PUBLIC_SALE_LABEL,
                ],
                'clients' => $clients->map(fn (Tercero $client): array => [
                    'id' => (int) $client->id,
                    'document_type' => $client->tipo_documento,
                    'document' => $client->numero_documento,
                    'name' => $client->nombre_razon_social,
                    'phone' => $client->telefono,
                ])->values(),
                'products' => $formattedProducts,
                'scale' => $scales[0],
                'scales' => $scales,
            ],
        ]);
    }

    public function updateConfiguration(
        UpdateProductDispatchConfigurationRequest $request,
    ): JsonResponse {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $configuration = $this->configuration->update(
            $companyId,
            (int) $branch->id,
            $request->validated(),
        );

        return response()->json([
            'message' => 'Configuración de despacho actualizada correctamente.',
            'data' => $configuration,
        ]);
    }

    public function updateCustomerDisplayImage(
        UpdateProductDispatchCustomerDisplayImageRequest $request,
    ): JsonResponse {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $configuration = $this->configuration->updateCustomerDisplayImage(
            $companyId,
            (int) $branch->id,
            $request->file('image'),
            $request->boolean('remove_image'),
        );

        return response()->json([
            'message' => 'Imagen de la pantalla cliente actualizada correctamente.',
            'data' => $configuration,
        ]);
    }

    public function customerDisplayImage(Request $request): StreamedResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $path = $this->configuration->customerDisplayImagePath(
            $companyId,
            (int) $branch->id,
        );

        abort_unless($path && Storage::disk('public')->exists($path), 404);

        return Storage::disk('public')->response($path, null, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(StoreProductDispatchTicketRequest $request): JsonResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $dispatchConfiguration = $this->configuration->configuration(
            $companyId,
            (int) $branch->id,
        );
        $result = $this->dispatches->register(
            $companyId,
            $branch,
            $this->context->actor($request, (int) $branch->id),
            $request->validated(),
            $dispatchConfiguration['product_ticket_title'],
            $request->station(),
        );

        return response()->json([
            'message' => $result['already_registered']
                ? 'El despacho de productos ya estaba registrado.'
                : 'Despacho de productos registrado correctamente.',
            'already_registered' => $result['already_registered'],
            'data' => $this->formatTicket(
                $result['ticket'],
                $dispatchConfiguration['product_ticket_title'],
            ),
        ], $result['already_registered'] ? 200 : 201);
    }

    public function truckLabel(Request $request, string $barcode): JsonResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $reception = $this->truckDispatches
            ->receptions(
                $companyId,
                (int) $branch->id,
                [['barcode' => $barcode]],
                false,
            )
            ->first();

        return response()->json([
            'data' => [
                'id' => (int) $reception->id,
                'barcode' => ProductReceptionBarcode::forId((int) $reception->id),
                'code' => (string) $reception->codigo,
                'product_id' => (int) $reception->producto_despacho_id,
                'product_name' => (string) $reception->producto_nombre_snapshot,
                'weight_kg' => (float) $reception->peso_kg,
                'weight_source' => (string) $reception->origen_peso,
                'price_mode' => (string) $reception->producto->modo_precio,
                'unit_price' => (float) $reception->producto->precio_venta,
                'amount' => (float) $this->truckDispatches->labelAmount($reception),
                'received_at' => $reception->recibido_at?->toISOString(),
            ],
        ]);
    }

    public function storeTruck(StoreProductDispatchTruckTicketRequest $request): JsonResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $dispatchConfiguration = $this->configuration->configuration(
            $companyId,
            (int) $branch->id,
        );
        $result = $this->truckDispatches->register(
            $companyId,
            $branch,
            $this->context->actor($request, (int) $branch->id),
            $request->validated(),
            $dispatchConfiguration['product_ticket_title'],
        );

        return response()->json([
            'message' => $result['already_registered']
                ? 'El despacho del camión ya estaba registrado.'
                : 'Despacho mayorista registrado correctamente.',
            'already_registered' => $result['already_registered'],
            'data' => $this->formatTicket(
                $result['ticket'],
                $dispatchConfiguration['product_ticket_title'],
            ),
        ], $result['already_registered'] ? 200 : 201);
    }

    public function index(ListProductDispatchTicketsRequest $request): JsonResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        // Keep the aggregate, page and eager-loaded lines on one database
        // snapshot so a concurrent correction cannot produce a mixed response.
        $result = DB::transaction(fn (): array => $this->dispatches->tickets(
            $companyId,
            $branch,
            $request->validated(),
        ));
        $dispatchConfiguration = $this->configuration->configuration(
            $companyId,
            (int) $branch->id,
        );

        return response()->json([
            'data' => [
                'tickets' => $result['tickets']
                    ->map(fn (TicketDespachoProducto $ticket): array => $this->formatTicket(
                        $ticket,
                        $dispatchConfiguration['product_ticket_title'],
                    ))
                    ->values(),
                'summary' => $result['summary'],
                'pagination' => $result['pagination'],
                'applied_filters' => $result['applied_filters'],
            ],
        ]);
    }

    public function show(Request $request, int $ticket): JsonResponse
    {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $dispatch = DB::transaction(fn (): TicketDespachoProducto => TicketDespachoProducto::query()
            ->where('empresa_id', $companyId)
            ->where('sucursal_id', $branch->id)
            ->where('estado', TicketDespachoProducto::STATUS_REGISTERED)
            ->with([
                'sucursal',
                'cliente',
                'creador',
                'pesadas.producto',
                'pesadas.variacion',
            ])
            ->findOrFail($ticket));
        $dispatchConfiguration = $this->configuration->configuration(
            $companyId,
            (int) $branch->id,
        );

        return response()->json([
            'data' => $this->formatTicket(
                $dispatch,
                $dispatchConfiguration['product_ticket_title'],
            ),
        ]);
    }

    public function update(
        UpdateProductDispatchTicketRequest $request,
        int $ticket,
    ): JsonResponse {
        return $this->saveCorrection($request, $ticket);
    }

    public function updatePrices(
        UpdateProductDispatchTicketPricesRequest $request,
        int $ticket,
    ): JsonResponse {
        return $this->saveCorrection($request, $ticket);
    }

    private function saveCorrection(
        UpdateProductDispatchTicketRequest|UpdateProductDispatchTicketPricesRequest $request,
        int $ticket,
    ): JsonResponse {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);
        $updated = $this->dispatches->updateTicket(
            $companyId,
            $branch,
            $this->context->actor($request, (int) $branch->id),
            $ticket,
            $request->validated(),
            $request->ip(),
        );
        $dispatchConfiguration = $this->configuration->configuration(
            $companyId,
            (int) $branch->id,
        );

        return response()->json([
            'message' => 'Ticket de despacho actualizado correctamente.',
            'data' => $this->formatTicket(
                $updated,
                $dispatchConfiguration['product_ticket_title'],
            ),
        ]);
    }

    public function destroy(
        DeleteProductDispatchTicketRequest $request,
        int $ticket,
    ): JsonResponse {
        $companyId = $this->context->companyId($request);
        $branch = $this->context->branch($request);

        $this->dispatches->deleteTicket(
            $companyId,
            $branch,
            $this->context->actor($request, (int) $branch->id),
            $ticket,
            (string) $request->validated('version'),
            $request->ip(),
        );

        return response()->json([
            'message' => 'Ticket de despacho eliminado correctamente.',
        ]);
    }

    /** @return array<string, mixed> */
    private function formatTicket(
        TicketDespachoProducto $ticket,
        string $ticketTitle,
    ): array {
        $effectiveTicketTitle = trim((string) $ticket->titulo_ticket_snapshot)
            ?: $ticketTitle;
        $branchTimezone = (string) ($ticket->sucursal?->zona_horaria ?: config('app.timezone'));

        return [
            'id' => (int) $ticket->id,
            'draft_id' => $ticket->referencia_externa,
            'station' => $ticket->puesto,
            ...($ticket->isTruckDispatch() ? [
                'dispatch_type' => 'CAMIONES',
                'truck_reference' => $ticket->referencia_camion,
            ] : []),
            'code' => $ticket->codigo,
            'list_number' => $ticket->numero_lista !== null
                ? (int) $ticket->numero_lista
                : null,
            'status' => $ticket->estado,
            'operating_date' => $ticket->fecha_operativa?->format('Y-m-d'),
            'registered_at' => $ticket->registrado_at?->toISOString(),
            'registered_at_local' => $ticket->registrado_at
                ?->copy()
                ->setTimezone($branchTimezone)
                ->format('Y-m-d\TH:i:s'),
            'updated_at' => $ticket->updated_at?->toISOString(),
            'version' => $ticket->updated_at?->toISOString(),
            'product_ticket_title' => $effectiveTicketTitle,
            'ticket_title' => $effectiveTicketTitle,
            'ticket_message' => $ticket->mensaje_ticket_snapshot,
            'currency' => $ticket->moneda,
            'branch' => $ticket->sucursal
                ? [
                    'id' => (int) $ticket->sucursal->id,
                    'code' => $ticket->sucursal->codigo,
                    'name' => $ticket->sucursal->nombre,
                    'timezone' => $ticket->sucursal->zona_horaria,
                ]
                : null,
            'creator' => $ticket->creador
                ? [
                    'id' => (int) $ticket->creador->id,
                    'name' => $ticket->creador->nombre,
                ]
                : null,
            'customer_type' => $ticket->tipo_cliente,
            'customer_label' => $ticket->cliente_nombre_snapshot,
            'client' => $ticket->cliente_id
                ? [
                    'id' => (int) $ticket->cliente_id,
                    'document_type' => $ticket->cliente_tipo_documento_snapshot,
                    'document' => $ticket->cliente_numero_documento_snapshot,
                    'name' => $ticket->cliente_nombre_snapshot,
                ]
                : null,
            'totals' => [
                'weighings' => $ticket->pesadas->count(),
                'quantity' => (int) $ticket->cantidad_total,
                'read_weight_kg' => (float) $ticket->peso_leido_total_kg,
                'waste_grams' => (int) $ticket->merma_total_gramos,
                'waste_weight_kg' => round((int) $ticket->merma_total_gramos / 1000, 3),
                'tare_grams' => (int) $ticket->tara_total_gramos,
                'net_weight_kg' => (float) $ticket->peso_neto_total_kg,
                'subtotal' => (float) $ticket->subtotal,
                'amount' => (float) $ticket->total,
            ],
            'weighings' => $ticket->pesadas->map(function ($weighing) use ($branchTimezone): array {
                $weighedAt = $weighing->getRawOriginal('pesada_at')
                    ? CarbonImmutable::parse(
                        (string) $weighing->getRawOriginal('pesada_at'),
                        $branchTimezone,
                    )
                    : null;
                $productImageUrl = $weighing->producto
                    ? $this->productImageUrl($weighing->producto)
                    : null;
                $variationImageUrl = $weighing->variacion
                    ? $this->variationImageUrl($weighing->variacion)
                    : null;

                return [
                    'id' => (int) $weighing->id,
                    'number' => (int) $weighing->numero,
                    ...($weighing->recepcion_id ? [
                        'reception_id' => (int) $weighing->recepcion_id,
                        'barcode' => ProductReceptionBarcode::forId((int) $weighing->recepcion_id),
                    ] : []),
                    'product' => [
                        'id' => (int) $weighing->producto_despacho_id,
                        'name' => $weighing->producto_nombre_snapshot,
                        'image_url' => $productImageUrl,
                    ],
                    'variation' => $weighing->variacion_producto_despacho_id
                        ? [
                            'id' => (int) $weighing->variacion_producto_despacho_id,
                            'name' => $weighing->variacion_nombre_snapshot,
                            'image_url' => $variationImageUrl,
                        ]
                        : null,
                    'quantity' => (int) $weighing->cantidad,
                    'price_mode' => $weighing->modo_precio_snapshot,
                    'catalog_price' => (float) $weighing->precio_catalogo_snapshot,
                    'unit_price' => (float) $weighing->precio_venta_snapshot,
                    'price_origin' => $weighing->origen_precio,
                    'weight_source' => $weighing->origen_peso,
                    'read_weight_kg' => (float) $weighing->peso_leido_kg,
                    'catalog_waste_grams_per_unit' => (int) $weighing->merma_catalogo_gramos_unidad,
                    'waste_grams_per_unit' => (int) $weighing->merma_aplicada_gramos_unidad,
                    'catalog_waste_total_grams' => (int) $weighing->merma_catalogo_gramos_unidad
                        * (int) $weighing->cantidad,
                    'waste_total_grams' => (int) $weighing->merma_total_gramos,
                    'waste_weight_kg' => round((int) $weighing->merma_total_gramos / 1000, 3),
                    'tare_grams' => (int) $weighing->tara_gramos,
                    'net_weight_kg' => (float) $weighing->peso_neto_kg,
                    'amount' => (float) $weighing->importe,
                    'weighed_at' => $weighedAt?->toISOString(),
                    'weighed_at_local' => $weighedAt?->format('Y-m-d\TH:i:s'),
                ];
            })->values(),
        ];
    }

    private function productImageUrl(ProductoDespacho $product): ?string
    {
        return $product->imagen_path
            ? "/api/v1/productos-despacho/{$product->id}/imagen?v=".$product->updated_at?->timestamp
            : null;
    }

    private function variationImageUrl(VariacionProductoDespacho $variation): ?string
    {
        return $variation->imagen_path
            ? "/api/v1/productos-despacho/{$variation->producto_despacho_id}/variaciones/{$variation->id}/imagen?v=".$variation->updated_at?->timestamp
            : null;
    }
}
