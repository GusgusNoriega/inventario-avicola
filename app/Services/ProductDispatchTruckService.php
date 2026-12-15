<?php

namespace App\Services;

use App\Models\PesadaDespachoProducto;
use App\Models\ProductDispatchReception;
use App\Models\ProductoDespacho;
use App\Models\Tercero;
use App\Models\TerceroRole;
use App\Models\TicketDespachoProducto;
use App\Models\User;
use App\Support\ProductReceptionBarcode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductDispatchTruckService
{
    private const MAX_TOTAL_WEIGHT_KG = 999999999.999;

    private const MAX_TOTAL_AMOUNT = 999999999999.99;

    public function __construct(
        private readonly ProductDispatchSaleDocumentService $saleDocuments,
        private readonly AccessAuditService $audit,
    ) {}

    /**
     * Registra una de las tres cargas del puesto de camiones. Las etiquetas
     * se vuelven a bloquear dentro de la misma transacción para que el
     * escáner pueda trabajar con varias pantallas sin duplicar mercancía.
     *
     * @param  object{id: int, zona_horaria: string}  $branch
     * @param  array<string, mixed>  $data
     * @return array{ticket: TicketDespachoProducto, already_registered: bool}
     */
    public function register(
        int $companyId,
        object $branch,
        User $actor,
        array $data,
        string $ticketTitle,
    ): array {
        return DB::transaction(function () use (
            $companyId,
            $branch,
            $actor,
            $data,
            $ticketTitle,
        ): array {
            $company = DB::table('empresas')
                ->where('id', $companyId)
                ->lockForUpdate()
                ->first(['id', 'moneda', 'hora_corte_operativo', 'mensaje_ticket']);

            if (! $company) {
                throw ValidationException::withMessages([
                    'draft_id' => 'La empresa de esta operación ya no se encuentra disponible.',
                ]);
            }

            $lockedBranch = DB::table('sucursales')
                ->where('id', $branch->id)
                ->where('empresa_id', $companyId)
                ->where('estado', 'ACTIVO')
                ->lockForUpdate()
                ->first(['id', 'zona_horaria']);

            if (! $lockedBranch) {
                throw ValidationException::withMessages([
                    'draft_id' => 'La sucursal de esta operación ya no se encuentra disponible.',
                ]);
            }

            $existing = TicketDespachoProducto::query()
                ->where('empresa_id', $companyId)
                ->where('referencia_externa', $data['draft_id'])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ((int) $existing->sucursal_id !== (int) $branch->id) {
                    throw ValidationException::withMessages([
                        'draft_id' => 'Este identificador ya pertenece a otra sucursal.',
                    ]);
                }

                if (! $existing->isTruckDispatch()) {
                    throw ValidationException::withMessages([
                        'draft_id' => 'Este identificador ya pertenece a otro puesto de despacho.',
                    ]);
                }

                if ($existing->estado === TicketDespachoProducto::STATUS_DELETED) {
                    abort(409, 'Este despacho ya fue eliminado y no puede volver a registrarse con el mismo identificador.');
                }

                $loaded = $this->loadTicket($existing);
                $this->assertSameDraft($loaded, $data);

                return [
                    'ticket' => $loaded,
                    'already_registered' => true,
                ];
            }

            $client = $this->resolveClient($companyId, $data['client_id'] ?? null);
            $dispatchTime = CarbonImmutable::now((string) $lockedBranch->zona_horaria);
            $operatingDate = $this->resolveOperatingDate(
                $dispatchTime,
                (string) $lockedBranch->zona_horaria,
                (string) ($company->hora_corte_operativo ?: '21:00:00'),
            );
            $receptions = $this->receptions(
                $companyId,
                (int) $lockedBranch->id,
                $data['items'],
                true,
            );
            $prepared = $receptions->map(
                fn (ProductDispatchReception $reception): array => $this->prepareReception(
                    $reception,
                    $dispatchTime,
                ),
            );
            $totals = $this->totals($prepared);
            $ticket = TicketDespachoProducto::query()->create([
                'empresa_id' => $companyId,
                'sucursal_id' => $branch->id,
                'referencia_externa' => $data['draft_id'],
                'puesto' => TicketDespachoProducto::TRUCK_STATION,
                'referencia_camion' => filled($data['truck_reference'] ?? null)
                    ? trim((string) $data['truck_reference'])
                    : null,
                'numero_lista' => (int) $data['list_number'],
                'codigo' => $this->nextTruckCode($companyId, $operatingDate),
                'titulo_ticket_snapshot' => $ticketTitle,
                'mensaje_ticket_snapshot' => filled($company->mensaje_ticket)
                    ? trim((string) $company->mensaje_ticket)
                    : null,
                'fecha_operativa' => $operatingDate->format('Y-m-d'),
                'cliente_id' => $client?->id,
                'tipo_cliente' => $client
                    ? TicketDespachoProducto::CUSTOMER_REGISTERED
                    : TicketDespachoProducto::CUSTOMER_PUBLIC,
                'cliente_tipo_documento_snapshot' => $client?->tipo_documento,
                'cliente_numero_documento_snapshot' => $client?->numero_documento,
                'cliente_nombre_snapshot' => $client?->nombre_razon_social
                    ?? TicketDespachoProducto::PUBLIC_SALE_LABEL,
                'moneda' => strtoupper((string) ($company->moneda ?: 'PEN')),
                'cantidad_total' => $totals['quantity'],
                'peso_leido_total_kg' => $totals['read_weight_kg'],
                'merma_total_gramos' => 0,
                'tara_total_gramos' => 0,
                'peso_neto_total_kg' => $totals['net_weight_kg'],
                'subtotal' => $totals['amount'],
                'total' => $totals['amount'],
                'estado' => TicketDespachoProducto::STATUS_REGISTERED,
                'registrado_at' => now(),
                'created_by' => $actor->id,
            ]);

            foreach ($prepared as $index => $weighing) {
                PesadaDespachoProducto::query()->create([
                    'ticket_despacho_producto_id' => $ticket->id,
                    'numero' => $index + 1,
                    'producto_despacho_id' => $weighing['product']->id,
                    'variacion_producto_despacho_id' => null,
                    'lectura_balanza_id' => null,
                    'recepcion_id' => $weighing['reception']->id,
                    'producto_nombre_snapshot' => $weighing['reception']->producto_nombre_snapshot,
                    'variacion_nombre_snapshot' => null,
                    'modo_precio_snapshot' => $weighing['price_mode'],
                    'precio_catalogo_snapshot' => $weighing['unit_price'],
                    'precio_venta_snapshot' => $weighing['unit_price'],
                    'origen_precio' => PesadaDespachoProducto::PRICE_CATALOG,
                    'cantidad' => 1,
                    'origen_peso' => PesadaDespachoProducto::WEIGHT_RECEPTION,
                    'peso_leido_kg' => $weighing['read_weight_kg'],
                    'merma_catalogo_gramos_unidad' => 0,
                    'merma_aplicada_gramos_unidad' => 0,
                    'merma_total_gramos' => 0,
                    'tara_gramos' => 0,
                    'peso_neto_kg' => $weighing['net_weight_kg'],
                    'importe' => $weighing['amount'],
                    'pesada_at' => $weighing['weighed_at'],
                    'created_by' => $actor->id,
                ]);
            }

            $ticket = $this->loadTicket($ticket);
            $this->saleDocuments->create($companyId, $ticket, $actor);
            $this->audit->record(
                $companyId,
                (int) $actor->id,
                'tickets_despacho_productos',
                (int) $ticket->id,
                'REGISTRAR',
                null,
                [
                    'codigo' => $ticket->codigo,
                    'referencia_externa' => $ticket->referencia_externa,
                    'puesto' => $ticket->puesto,
                    'referencia_camion' => $ticket->referencia_camion,
                    'numero_lista' => $ticket->numero_lista,
                    'cliente_id' => $ticket->cliente_id,
                    'tipo_cliente' => $ticket->tipo_cliente,
                    'total' => $ticket->total,
                    'pesadas' => $ticket->pesadas->map(fn (PesadaDespachoProducto $weighing): array => [
                        'numero' => $weighing->numero,
                        'recepcion_id' => $weighing->recepcion_id,
                        'producto_id' => $weighing->producto_despacho_id,
                        'peso_neto_kg' => $weighing->peso_neto_kg,
                        'importe' => $weighing->importe,
                    ])->values()->all(),
                ],
            );

            return [
                'ticket' => $ticket,
                'already_registered' => false,
            ];
        }, 3);
    }

    /**
     * El escaneo es una consulta. Al confirmar el ticket se vuelven a leer y
     * bloquear todas las etiquetas, en el mismo orden para cualquier columna.
     *
     * @param  list<array{barcode: string, price_mode?: string, unit_price?: numeric}>  $items
     * @return Collection<int, ProductDispatchReception>
     */
    public function receptions(int $companyId, int $branchId, array $items, bool $confirm): Collection
    {
        $ids = collect($items)->map(function (array $item, int $index): int {
            $id = ProductReceptionBarcode::ticketId($item['barcode']);
            if ($id === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.barcode" => "El código {$item['barcode']} no es una etiqueta de recepción válida.",
                ]);
            }

            return $id;
        });

        $receptions = ProductDispatchReception::query()
            ->where('empresa_id', $companyId)
            ->where('sucursal_id', $branchId)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->when($confirm, fn ($query) => $query->lockForUpdate())
            ->with(['producto' => fn ($query) => $query
                ->where('empresa_id', $companyId)
                ->where('estado', ProductoDespacho::STATUS_ACTIVE)
                ->orderBy('id')
                ->when($confirm, fn ($query) => $query->lockForUpdate())])
            ->get()->keyBy('id');

        // Un ticket eliminado conserva el vínculo histórico pero libera la etiqueta.
        $used = PesadaDespachoProducto::query()
            ->join('tickets_despacho_productos as ticket', 'ticket.id', '=', 'ticket_despacho_producto_id')
            ->where('ticket.estado', TicketDespachoProducto::STATUS_REGISTERED)
            ->whereIn('recepcion_id', $receptions->keys())
            ->when($confirm, fn ($query) => $query->lockForUpdate())
            ->pluck('ticket.codigo', 'recepcion_id');

        return $ids->map(function (int $id, int $index) use ($receptions, $used, $items, $confirm): ProductDispatchReception {
            $item = $items[$index];
            $barcode = $item['barcode'];
            $reception = $receptions->get($id);
            if (! $reception && ! $confirm) {
                abort(404, 'No se encontró la etiqueta en esta sucursal.');
            }

            $error = match (true) {
                ! $reception => "La etiqueta {$barcode} no está disponible en esta sucursal.",
                $used->has($id) => "La etiqueta {$barcode} ya se despachó en el ticket {$used->get($id)}.",
                ! $reception->producto => "El producto de la etiqueta {$barcode} ya no está activo.",
                $confirm && ! $this->priceMatches($item, $reception->producto->modo_precio, $reception->producto->precio_venta) => "El precio o el modo de venta de la etiqueta {$barcode} cambió. Retírala y vuelve a escanearla.",
                default => null,
            };
            if ($error !== null) {
                throw ValidationException::withMessages(["items.{$index}.barcode" => $error]);
            }

            return $reception;
        });
    }

    /** @param  array<string, mixed>  $item */
    private function prepareReception(ProductDispatchReception $reception, CarbonImmutable $dispatchTime): array
    {
        $priceMode = (string) $reception->producto->modo_precio;
        $unitPrice = round((float) $reception->producto->precio_venta, 4, PHP_ROUND_HALF_UP);
        $readWeight = round((float) $reception->peso_kg, 3, PHP_ROUND_HALF_UP);
        $netWeight = $readWeight;
        $amountBase = $priceMode === ProductoDespacho::PRICE_MODE_KG ? $netWeight : 1;
        $amount = round($amountBase * $unitPrice, 2, PHP_ROUND_HALF_UP);

        if ($amount < 0.01) {
            throw ValidationException::withMessages([
                'items' => 'El total del ticket debe ser mayor o igual a 0.01.',
            ]);
        }

        return [
            'reception' => $reception,
            'product' => $reception->producto,
            'price_mode' => $priceMode,
            'unit_price' => $unitPrice,
            'read_weight_kg' => $readWeight,
            'net_weight_kg' => $netWeight,
            'amount' => $amount,
            'weighed_at' => $dispatchTime,
        ];
    }

    /** @param  Collection<int, array<string, mixed>>  $prepared */
    private function totals(Collection $prepared): array
    {
        $readWeight = round((float) $prepared->sum('read_weight_kg'), 3, PHP_ROUND_HALF_UP);
        $amount = round((float) $prepared->sum('amount'), 2, PHP_ROUND_HALF_UP);

        if ($readWeight > self::MAX_TOTAL_WEIGHT_KG) {
            throw ValidationException::withMessages([
                'items' => 'El peso acumulado del ticket excede el máximo permitido.',
            ]);
        }

        if ($amount > self::MAX_TOTAL_AMOUNT || $amount < 0.01) {
            throw ValidationException::withMessages([
                'items' => 'El total del ticket no es válido.',
            ]);
        }

        return [
            'quantity' => $prepared->count(),
            'read_weight_kg' => $readWeight,
            'net_weight_kg' => $readWeight,
            'amount' => $amount,
        ];
    }

    private function resolveOperatingDate(
        CarbonImmutable $dispatchTime,
        string $timezone,
        string $cutoff,
    ): CarbonImmutable {
        $local = $dispatchTime->setTimezone($timezone);
        $cutoffAt = $local->startOfDay()->setTimeFromTimeString($cutoff);
        $date = $local->greaterThanOrEqualTo($cutoffAt) ? $local->addDay() : $local;

        return CarbonImmutable::createFromFormat('Y-m-d', $date->format('Y-m-d'), $timezone)
            ->startOfDay();
    }

    private function nextTruckCode(int $companyId, CarbonImmutable $operatingDate): string
    {
        $prefix = 'CM-'.$operatingDate->format('Ymd').'-';
        $next = TicketDespachoProducto::query()
            ->where('empresa_id', $companyId)
            ->where('codigo', 'like', $prefix.'%')
            ->lockForUpdate()
            ->pluck('codigo')
            ->map(fn (string $code): int => ctype_digit(substr($code, strlen($prefix)))
                ? (int) substr($code, strlen($prefix))
                : 0)
            ->max() + 1;

        return $prefix.str_pad((string) $next, 3, '0', STR_PAD_LEFT);
    }

    private function resolveClient(int $companyId, mixed $clientId): ?Tercero
    {
        if (! filled($clientId)) {
            return null;
        }

        $client = Tercero::query()
            ->where('empresa_id', $companyId)
            ->where('estado', Tercero::STATUS_ACTIVE)
            ->conRol(TerceroRole::CLIENT)
            ->lockForUpdate()
            ->find((int) $clientId);

        if (! $client) {
            throw ValidationException::withMessages([
                'client_id' => 'El cliente seleccionado no está disponible.',
            ]);
        }

        return $client;
    }

    private function loadTicket(TicketDespachoProducto $ticket): TicketDespachoProducto
    {
        return $ticket->load([
            'sucursal',
            'cliente',
            'creador',
            'pesadas.producto',
            'pesadas.variacion',
        ]);
    }

    /** @return array<string, mixed> */
    public function weighing(ProductDispatchReception $reception, CarbonImmutable $dispatchTime): array
    {
        return [
            'reception_id' => (int) $reception->id,
            'product_id' => (int) $reception->producto_despacho_id,
            'product_name' => $reception->producto_nombre_snapshot,
            'price_mode' => $reception->producto->modo_precio,
            'unit_price' => $reception->producto->precio_venta,
            'quantity' => 1,
            'read_weight_kg' => $reception->peso_kg,
            'weight_source' => PesadaDespachoProducto::WEIGHT_RECEPTION,
            'waste_total_grams' => 0,
            'tare_grams' => 0,
            'weighed_at' => $dispatchTime,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function assertSameDraft(TicketDespachoProducto $ticket, array $data): void
    {
        // El reintento se compara con la venta original, incluso si cambió el catálogo.
        $matches = $ticket->numero_lista === (int) $data['list_number']
            && (int) $ticket->cliente_id === (int) ($data['client_id'] ?? 0)
            && $ticket->referencia_camion === ($data['truck_reference'] ?? null)
            && $ticket->pesadas->count() === count($data['items'])
            && $ticket->pesadas->every(function (PesadaDespachoProducto $weighing, int $index) use ($data): bool {
                $item = $data['items'][$index];

                return ProductReceptionBarcode::forId((int) $weighing->recepcion_id) === $item['barcode']
                    && $this->priceMatches($item, $weighing->modo_precio_snapshot, $weighing->precio_venta_snapshot);
            });
        abort_unless($matches, 409, 'Esta lista ya se despachó con otros datos. Revisa el ticket guardado.');
    }

    /** @param  array<string, mixed>  $item */
    private function priceMatches(array $item, string $mode, string $price): bool
    {
        return $item['price_mode'] === $mode
            && $this->normalizePrice($item['unit_price'] ?? null) === $this->normalizePrice($price);
    }

    private function normalizePrice(mixed $value): string
    {
        $raw = trim((string) $value);

        if (! preg_match('/^\d+(?:\.\d{1,4})?$/D', $raw)) {
            return '';
        }

        [$integer, $fraction] = array_pad(explode('.', $raw, 2), 2, '');

        return ltrim($integer, '0').'.'.str_pad($fraction, 4, '0');
    }
}
