<?php

namespace App\Services;

use App\Models\Comprobante;
use App\Models\Pago;
use App\Models\ProductoDespacho;
use App\Models\TicketDespachoProducto;
use App\Models\User;
use App\Support\FinancialMoney;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductDispatchSaleDocumentService
{
    public function __construct(
        private readonly AccessAuditService $audit,
    ) {}

    public function create(
        int $companyId,
        TicketDespachoProducto $ticket,
        User $actor,
    ): int {
        return $this->sync($companyId, $ticket, $actor);
    }

    public function sync(
        int $companyId,
        TicketDespachoProducto $ticket,
        User $actor,
        ?string $ip = null,
        ?string $correctionReason = null,
        bool $clientOnly = false,
    ): int {
        $ticket->loadMissing(['cliente', 'pesadas']);
        $originKey = "VENTA:TICKET_PRODUCTOS:{$ticket->id}";
        $existing = DB::table('comprobantes')
            ->where('empresa_id', $companyId)
            ->where('origen_clave', $originKey)
            ->lockForUpdate()
            ->first();

        if ($existing && $existing->estado === Comprobante::STATUS_VOIDED) {
            throw ValidationException::withMessages([
                'weighings' => 'El comprobante financiero asociado está anulado y no puede reactivarse mediante una corrección del ticket.',
            ]);
        }

        $applied = $existing
            ? FinancialMoney::subtract(
                FinancialMoney::normalize((string) $existing->total),
                FinancialMoney::normalize((string) $existing->saldo_pendiente),
            )
            : '0.00';
        $total = FinancialMoney::normalize((string) $ticket->total);

        if (FinancialMoney::compare($applied, '0.00') < 0) {
            throw ValidationException::withMessages([
                'weighings' => 'El comprobante asociado tiene un saldo financiero inconsistente y no puede corregirse.',
            ]);
        }

        if ($clientOnly || ($existing && (int) $existing->tercero_id !== (int) $ticket->cliente_id)) {
            $this->assertClientChangeAllowed($ticket, $existing, $applied, $clientOnly);
        }

        if (FinancialMoney::compare($total, $applied) < 0) {
            throw ValidationException::withMessages([
                'weighings' => "El nuevo total no puede ser menor que lo ya cobrado ({$applied} {$ticket->moneda}).",
            ]);
        }

        $balance = FinancialMoney::subtract($total, $applied);
        $status = match (true) {
            FinancialMoney::compare($balance, '0.00') === 0 => Comprobante::STATUS_PAID,
            FinancialMoney::compare($applied, '0.00') > 0 => Comprobante::STATUS_PARTIAL,
            default => Comprobante::STATUS_PENDING,
        };
        $now = now();
        $clientValues = [
            'tercero_id' => $ticket->cliente_id,
            'contraparte_tipo_documento_snapshot' => $ticket->cliente_tipo_documento_snapshot,
            'contraparte_numero_documento_snapshot' => $ticket->cliente_numero_documento_snapshot,
            'contraparte_nombre_snapshot' => $ticket->cliente_nombre_snapshot,
            'contraparte_direccion_snapshot' => $existing && (int) $existing->tercero_id === (int) $ticket->cliente_id
                ? $existing->contraparte_direccion_snapshot
                : $ticket->cliente?->direccion,
            'updated_at' => $now,
        ];
        $onlyChangeOwner = $clientOnly && $existing !== null;
        $values = $onlyChangeOwner ? $clientValues : [
            ...$clientValues,
            'empresa_id' => $companyId,
            'operacion' => Comprobante::OPERATION_SALE,
            'naturaleza' => Comprobante::NATURE_CHARGE,
            'tipo_documento' => 'INTERNO',
            'codigo' => "VPD-{$ticket->id}",
            'origen_codigo' => 'AUTOMATICO',
            'origen_clave' => $originKey,
            'fecha_emision' => $ticket->fecha_operativa->format('Y-m-d'),
            'fecha_vencimiento' => $ticket->fecha_operativa->format('Y-m-d'),
            'moneda' => $ticket->moneda,
            'subtotal' => $total,
            'impuesto' => '0.00',
            'total' => $total,
            'saldo_pendiente' => $balance,
            'estado' => $status,
            'anulada_por' => null,
            'anulada_at' => null,
            'motivo_anulacion' => null,
        ];

        if ($existing) {
            DB::table('comprobantes')->where('id', $existing->id)->update($values);
            $documentId = (int) $existing->id;
            $action = $onlyChangeOwner ? 'CAMBIAR_CLIENTE' : 'REVALORIZAR';
        } else {
            $documentId = (int) DB::table('comprobantes')->insertGetId([
                ...$values,
                'created_by' => $actor->id,
                'created_at' => $now,
            ]);
            $action = 'GENERAR';
        }

        if (! $onlyChangeOwner) {
            $this->syncDetails($documentId, $ticket, $now);
        }
        DB::table('comprobante_tickets_despacho_productos')->updateOrInsert(
            [
                'comprobante_id' => $documentId,
                'ticket_despacho_producto_id' => $ticket->id,
            ],
            ['importe_aplicado' => $total],
        );

        $after = [
            ...($onlyChangeOwner ? (array) $existing : []),
            ...$values,
            'ticket_id' => (int) $ticket->id,
            'ticket_codigo' => (string) $ticket->codigo,
        ];
        if (filled($correctionReason)) {
            $after['correction_reason'] = trim((string) $correctionReason);
        }
        $this->audit->record(
            $companyId,
            (int) $actor->id,
            'comprobantes',
            $documentId,
            $action,
            $existing ? (array) $existing : null,
            $after,
            $ip,
        );

        return $documentId;
    }

    public function voidForDeletedTicket(
        int $companyId,
        TicketDespachoProducto $ticket,
        User $actor,
        ?string $ip = null,
    ): void {
        $originKey = "VENTA:TICKET_PRODUCTOS:{$ticket->id}";
        $documentIds = DB::table('comprobante_tickets_despacho_productos')
            ->where('ticket_despacho_producto_id', $ticket->id)
            ->pluck('comprobante_id')
            ->merge(
                DB::table('comprobantes')
                    ->where('empresa_id', $companyId)
                    ->where('origen_clave', $originKey)
                    ->pluck('id'),
            )
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->sort()
            ->values();

        if ($documentIds->isEmpty()) {
            return;
        }

        $documents = DB::table('comprobantes')
            ->where('empresa_id', $companyId)
            ->whereIn('id', $documentIds->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($documents->count() !== 1
            || $documents->count() !== $documentIds->count()
            || (string) $documents->first()->origen_clave !== $originKey) {
            abort(409, 'El comprobante financiero asociado al ticket es inconsistente y no puede eliminarse.');
        }

        $documentId = (int) $documents->first()->id;
        if ($this->hasActiveApplications($documentId)) {
            abort(409, 'No se puede eliminar el ticket porque ya tiene cobros o pagos aplicados.');
        }

        $hasInconsistentBalance = $documents->contains(
            fn (object $document): bool => $document->estado !== Comprobante::STATUS_VOIDED
                && ($document->estado !== Comprobante::STATUS_PENDING
                    || FinancialMoney::compare(
                        (string) $document->total,
                        (string) $document->saldo_pendiente,
                    ) !== 0),
        );

        if ($hasInconsistentBalance) {
            abort(409, 'El comprobante asociado tiene un saldo financiero inconsistente y no puede eliminarse.');
        }

        if ($this->hasOtherLinks($documentId, (int) $ticket->id)) {
            abort(409, 'El comprobante financiero asociado tiene otros documentos vinculados y no puede eliminarse.');
        }

        $details = DB::table('comprobante_detalles')
            ->whereIn('comprobante_id', $documentIds->all())
            ->orderBy('id')
            ->get()
            ->groupBy('comprobante_id');
        $links = DB::table('comprobante_tickets_despacho_productos')
            ->whereIn('comprobante_id', $documentIds->all())
            ->get()
            ->groupBy('comprobante_id');

        foreach ($documents as $document) {
            $documentId = (int) $document->id;
            $now = now();
            $after = [
                ...(array) $document,
                'saldo_pendiente' => '0.00',
                'estado' => Comprobante::STATUS_VOIDED,
                'updated_at' => $now,
            ];

            if ($document->estado !== Comprobante::STATUS_VOIDED) {
                $after['anulada_por'] = (int) $actor->id;
                $after['anulada_at'] = $now;
                $after['motivo_anulacion'] = null;
            }

            DB::table('comprobantes')->where('id', $documentId)->update([
                'saldo_pendiente' => $after['saldo_pendiente'],
                'estado' => $after['estado'],
                'anulada_por' => $after['anulada_por'],
                'anulada_at' => $after['anulada_at'],
                'motivo_anulacion' => $after['motivo_anulacion'],
                'updated_at' => $after['updated_at'],
            ]);

            $this->audit->record(
                $companyId,
                (int) $actor->id,
                'comprobantes',
                $documentId,
                'ANULAR',
                [
                    ...(array) $document,
                    'detalles' => $details->get($documentId, collect())
                        ->map(fn (object $detail): array => (array) $detail)
                        ->values()
                        ->all(),
                    'tickets_despacho_productos' => $links->get($documentId, collect())
                        ->map(fn (object $link): array => (array) $link)
                        ->values()
                        ->all(),
                ],
                [
                    ...$after,
                    'detalles' => $details->get($documentId, collect())
                        ->map(fn (object $detail): array => (array) $detail)
                        ->values()
                        ->all(),
                    'tickets_despacho_productos' => $links->get($documentId, collect())
                        ->map(fn (object $link): array => (array) $link)
                        ->values()
                        ->all(),
                ],
                $ip,
            );
        }
    }

    private function assertClientChangeAllowed(
        TicketDespachoProducto $ticket,
        ?object $document,
        string $applied,
        bool $clientOnly,
    ): void {
        $otherDocument = DB::table('comprobante_tickets_despacho_productos')
            ->where('ticket_despacho_producto_id', $ticket->id)
            ->when($document, fn ($query) => $query->where('comprobante_id', '!=', $document->id))
            ->exists();
        if ($otherDocument || ($document && $this->hasOtherLinks((int) $document->id, (int) $ticket->id))) {
            throw ValidationException::withMessages([
                'client_id' => 'El ticket tiene vínculos financieros compartidos. Revisa el comprobante antes de cambiar el cliente.',
            ]);
        }

        if (! $document) {
            return;
        }

        if (FinancialMoney::compare($applied, '0.00') > 0 || $this->hasActiveApplications((int) $document->id)) {
            throw ValidationException::withMessages([
                'client_id' => 'Este ticket tiene cobros o abonos aplicados. Revisa y revierte esos movimientos en su registro de origen antes de cambiar el cliente.',
            ]);
        }

        if ($document->estado !== Comprobante::STATUS_PENDING
            || $document->operacion !== Comprobante::OPERATION_SALE
            || $document->naturaleza !== Comprobante::NATURE_CHARGE
            || $document->moneda !== $ticket->moneda
            || ($clientOnly && FinancialMoney::compare((string) $document->total, (string) $ticket->total) !== 0)) {
            throw ValidationException::withMessages([
                'client_id' => 'El comprobante financiero no concuerda con el ticket. Revisa la venta antes de cambiar el cliente.',
            ]);
        }
    }

    private function hasActiveApplications(int $documentId): bool
    {
        return DB::table('pago_aplicaciones as application')
            ->join('pagos as payment', 'payment.id', '=', 'application.pago_id')
            ->where('application.comprobante_id', $documentId)
            ->where('payment.estado', Pago::STATUS_REGISTERED)
            ->whereNull('payment.reversa_de_pago_id')
            ->orderBy('application.pago_id')
            ->lockForUpdate()
            ->first(['application.pago_id']) !== null;
    }

    private function hasOtherLinks(int $documentId, int $ticketId): bool
    {
        return DB::table('comprobante_tickets_despacho_productos')
            ->where('comprobante_id', $documentId)
            ->where('ticket_despacho_producto_id', '!=', $ticketId)
            ->exists()
            || DB::table('comprobante_tickets')->where('comprobante_id', $documentId)->exists()
            || DB::table('comprobante_pesadas')->where('comprobante_id', $documentId)->exists()
            || DB::table('compras')->where('comprobante_id', $documentId)->exists();
    }

    private function syncDetails(
        int $documentId,
        TicketDespachoProducto $ticket,
        \DateTimeInterface $createdAt,
    ): void {
        DB::table('comprobante_detalles')
            ->where('comprobante_id', $documentId)
            ->delete();

        if ($ticket->pesadas->isEmpty()) {
            return;
        }

        DB::table('comprobante_detalles')->insert(
            $ticket->pesadas->map(function ($weighing) use ($documentId, $createdAt): array {
                $description = $weighing->variacion_nombre_snapshot
                    ? "{$weighing->producto_nombre_snapshot} · {$weighing->variacion_nombre_snapshot}"
                    : $weighing->producto_nombre_snapshot;

                return [
                    'comprobante_id' => $documentId,
                    'tipo_pollo_id' => null,
                    'producto_despacho_id' => $weighing->producto_despacho_id,
                    'variacion_producto_despacho_id' => $weighing->variacion_producto_despacho_id,
                    'descripcion' => $description,
                    'cantidad_aves' => null,
                    'cantidad_unidades' => $weighing->cantidad,
                    'peso_neto_kg' => $weighing->peso_neto_kg,
                    'modo_precio' => $weighing->modo_precio_snapshot,
                    'precio_kg' => $weighing->modo_precio_snapshot === ProductoDespacho::PRICE_MODE_KG
                        ? $weighing->precio_venta_snapshot
                        : null,
                    'precio_unitario' => $weighing->modo_precio_snapshot === ProductoDespacho::PRICE_MODE_UNIT
                        ? $weighing->precio_venta_snapshot
                        : null,
                    'subtotal' => $weighing->importe,
                    'created_at' => $createdAt,
                ];
            })->all(),
        );
    }
}
