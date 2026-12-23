<?php

namespace App\Services;

use App\Models\Pesada;
use App\Models\ReceptionSyncRecord;
use App\Models\Tercero;
use App\Models\TicketDespacho;
use App\Models\TipoPollo;
use App\Models\User;
use App\Support\FinancialMoney;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FinancialObligationService
{
    public function __construct(private readonly CustomerProductAccountService $productAccounts) {}

    /**
     * Values an offline dispatch without creating operational tickets or stock movements.
     * The caller supplies the price selected and retained exclusively on the server.
     */
    public function syncReceptionDispatch(
        ReceptionSyncRecord $record,
        User $actor,
        int $typeId,
        string $priceKg,
        bool $refreshCounterpartySnapshot = false,
    ): ?int {
        $companyId = (int) $record->company_id;
        $originKey = "VENTA:RECEPCION_SYNC:{$record->id}";
        $payload = $record->payload;

        if ($record->status === 'voided') {
            $this->voidDocument(
                $companyId,
                $originKey,
                $actor,
                'Despacho de recepción sincronizado anulado: '.($payload['void_reason'] ?? 'Sin motivo'),
                currentReadPayments: true,
            );

            return null;
        }

        $client = Tercero::query()->where('empresa_id', $companyId)
            ->findOrFail((int) $payload['destination_id']);
        $type = TipoPollo::query()->findOrFail($typeId);
        $rows = collect($payload['weighings'])->where('status', 'active')->values();
        $total = $rows->reduce(
            fn (string $sum, array $row): string => bcadd(
                $sum,
                FinancialMoney::weighingAmount(number_format((float) $row['net_weight_kg'], 3, '.', ''), $priceKg),
                2,
            ),
            '0.00',
        );
        if (bccomp($total, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'destination_id' => 'El despacho no tiene una valorización válida. Revisa la configuración de venta en el servidor antes de volver a sincronizar.',
            ]);
        }

        $localNumber = trim((string) ($payload['local_number'] ?? ''));
        $lines = collect([[
            'tipo_pollo_id' => $typeId,
            'descripcion' => mb_substr('Recepción sincronizada RPV-SYNC-'.$record->id.' · '.$record->uuid
                .($localNumber !== '' ? ' · Ticket local '.$localNumber : '').' · '.$type->nombre, 0, 250),
            'cantidad_aves' => (int) $rows->sum('birds'),
            'peso_neto_kg' => $rows->reduce(
                fn (string $sum, array $row): string => bcadd($sum, number_format((float) $row['net_weight_kg'], 3, '.', ''), 3),
                '0.000',
            ),
            'precio_kg' => $priceKg,
            'subtotal' => $total,
        ]]);
        if (bccomp($total, '999999999999.99', 2) > 0
            || bccomp($lines->first()['peso_neto_kg'], '999999999.999', 3) > 0) {
            throw ValidationException::withMessages([
                'weighings' => 'El despacho supera la capacidad de un comprobante. Divídelo en varios tickets antes de sincronizar.',
            ]);
        }
        $documentId = $this->upsertDocument(
            companyId: $companyId,
            actor: $actor,
            originKey: $originKey,
            attributes: [
                'tercero_id' => (int) $client->id,
                'operacion' => 'VENTA',
                'naturaleza' => 'CARGO',
                'tipo_documento' => 'INTERNO',
                'codigo' => 'RPV-SYNC-'.$record->id,
                'origen_codigo' => 'AUTOMATICO',
                'fecha_emision' => $record->operating_date->format('Y-m-d'),
                'fecha_vencimiento' => $record->operating_date->format('Y-m-d'),
                'moneda' => $this->companyCurrency($companyId),
                'subtotal' => $total,
                'impuesto' => '0.00',
                'total' => $total,
                'contraparte_tipo_documento_snapshot' => $client->tipo_documento,
                'contraparte_numero_documento_snapshot' => $client->numero_documento,
                'contraparte_nombre_snapshot' => $client->nombre_razon_social,
                'contraparte_direccion_snapshot' => $client->direccion,
            ],
            applicationSide: 'CXC',
            refreshCounterpartySnapshot: $refreshCounterpartySnapshot,
            currentReadPayments: true,
        );
        $this->syncDocumentDetails($companyId, $documentId, $lines);

        return $documentId;
    }

    /**
     * Genera o sincroniza el documento interno de venta de un ticket.
     *
     * Este método es idempotente por `origen_clave` y debe ejecutarse dentro de
     * la misma transacción que cierra el ticket.
     *
     * @return array{sale_document_id: ?int, purchase_document_ids: array<int, int>, pending_purchase_costs: int}
     */
    public function syncTicket(
        int $companyId,
        TicketDespacho $ticket,
        User $actor,
        bool $refreshCounterpartySnapshot = false,
    ): array {
        return DB::transaction(function () use (
            $companyId,
            $ticket,
            $actor,
            $refreshCounterpartySnapshot,
        ): array {
            DB::table('tickets_despacho')->where('id', $ticket->id)->lockForUpdate()->firstOrFail();
            $ticket = TicketDespacho::query()->findOrFail($ticket->id);
            $ticket->load([
                'jornada',
                'clienteDestino',
                'pesadas.tipoPollo',
                'precios',
            ]);

            $belongsToCompany = DB::table('sucursales')
                ->where('id', $ticket->jornada?->sucursal_id)
                ->where('empresa_id', $companyId)
                ->exists();

            abort_unless($belongsToCompany, 404);

            $saleDocumentId = $this->syncSaleDocument(
                $companyId,
                $ticket,
                $actor,
                $refreshCounterpartySnapshot,
            );

            return [
                'sale_document_id' => $saleDocumentId,
                // Se conservan estas claves temporalmente para no romper consumidores
                // mientras las obligaciones de proveedor migran al modulo de compras.
                'purchase_document_ids' => [],
                'pending_purchase_costs' => 0,
            ];
        }, 3);
    }

    private function syncSaleDocument(
        int $companyId,
        TicketDespacho $ticket,
        User $actor,
        bool $refreshCounterpartySnapshot,
    ): ?int {
        $isAnonymousRetail = $ticket->canal === TicketDespacho::CHANNEL_RETAIL
            && $ticket->cliente_destino_id === null;

        if (! $ticket->cliente_destino_id && ! $isAnonymousRetail) {
            return null;
        }

        $originKey = "VENTA:TICKET:{$ticket->id}";

        if ($ticket->estado === TicketDespacho::STATUS_VOIDED) {
            $this->voidDocument(
                $companyId,
                $originKey,
                $actor,
                $ticket->motivo_anulacion
                    ? "Ticket {$ticket->codigo} anulado: {$ticket->motivo_anulacion}"
                    : "El ticket {$ticket->codigo} fue anulado."
            );

            return null;
        }

        $records = $ticket->pesadas
            ->where('estado', Pesada::STATUS_ACTIVE)
            ->values();

        if ($records->isEmpty()) {
            $this->voidDocument($companyId, $originKey, $actor, 'El ticket ya no tiene pesadas activas.');

            return null;
        }

        $prices = $ticket->precios->keyBy('tipo_pollo_id');
        $recordsWithoutPrice = $prices->isNotEmpty()
            ? $records->reject(fn (Pesada $record): bool => $prices->has((int) $record->tipo_pollo_id))
            : collect();

        if ($recordsWithoutPrice->isNotEmpty()) {
            $typeNames = $recordsWithoutPrice
                ->map(fn (Pesada $record): string => (string) ($record->tipoPollo?->nombre ?? 'Pollo'))
                ->unique()
                ->values()
                ->implode(', ');

            throw ValidationException::withMessages([
                'ticket' => "El ticket tiene pesadas activas sin precio asignado ({$typeNames}). No se modificó el comprobante para evitar un total incorrecto.",
            ]);
        }

        $lines = $records
            ->groupBy('tipo_pollo_id')
            ->map(function (Collection $typeRecords, int|string $typeId) use ($prices): array {
                $price = $prices->get((int) $typeId);
                $priceKg = (string) ($price?->precio_kg ?? '0');
                $subtotal = '0.00';

                foreach ($typeRecords as $record) {
                    $subtotal = bcadd(
                        $subtotal,
                        FinancialMoney::weighingAmount((string) $record->peso_neto_kg, $priceKg),
                        2
                    );
                }

                return [
                    'tipo_pollo_id' => (int) $typeId,
                    'descripcion' => (string) ($typeRecords->first()?->tipoPollo?->nombre ?? 'Pollo'),
                    'cantidad_aves' => (int) $typeRecords->sum('cantidad_aves'),
                    'peso_neto_kg' => $this->decimalSum($typeRecords->pluck('peso_neto_kg'), 3),
                    'precio_kg' => $priceKg,
                    'subtotal' => $subtotal,
                ];
            })
            ->values();
        $total = $this->decimalSum($lines->pluck('subtotal'), 2);

        if (bccomp($total, '0.00', 2) <= 0) {
            $this->voidDocument($companyId, $originKey, $actor, 'El ticket ya no tiene un importe valorizado.');

            return null;
        }

        $nature = $ticket->tipo_operacion === TicketDespacho::OPERATION_RETURN
            ? 'ABONO'
            : 'CARGO';
        $client = $ticket->clienteDestino;
        $documentId = $this->upsertDocument(
            companyId: $companyId,
            actor: $actor,
            originKey: $originKey,
            attributes: [
                'tercero_id' => $client?->id,
                'operacion' => 'VENTA',
                'naturaleza' => $nature,
                'tipo_documento' => 'INTERNO',
                'codigo' => ($nature === 'ABONO' ? 'NCV-' : 'V-').$ticket->id,
                'origen_codigo' => 'AUTOMATICO',
                'fecha_emision' => $ticket->jornada?->fecha_operativa?->format('Y-m-d')
                    ?? now()->toDateString(),
                'fecha_vencimiento' => $ticket->jornada?->fecha_operativa?->format('Y-m-d')
                    ?? now()->toDateString(),
                'moneda' => $this->companyCurrency($companyId),
                'subtotal' => $total,
                'impuesto' => '0.00',
                'total' => $total,
                'contraparte_tipo_documento_snapshot' => $client?->tipo_documento,
                'contraparte_numero_documento_snapshot' => $client?->numero_documento,
                'contraparte_nombre_snapshot' => $client?->nombre_razon_social
                    ?? $ticket->observaciones
                    ?? 'VENTA MINORISTA SIN CLIENTE',
                'contraparte_direccion_snapshot' => $client?->direccion,
            ],
            applicationSide: 'CXC',
            refreshCounterpartySnapshot: $refreshCounterpartySnapshot,
        );

        $this->syncDocumentDetails($companyId, $documentId, $lines);

        DB::table('comprobante_tickets')->updateOrInsert(
            ['comprobante_id' => $documentId, 'ticket_id' => $ticket->id],
            ['importe_aplicado' => $total]
        );

        return $documentId;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertDocument(
        int $companyId,
        User $actor,
        string $originKey,
        array $attributes,
        string $applicationSide,
        bool $refreshCounterpartySnapshot = false,
        bool $currentReadPayments = false,
    ): int {
        $existing = DB::table('comprobantes')
            ->where('empresa_id', $companyId)
            ->where('origen_clave', $originKey)
            ->lockForUpdate()
            ->first();
        $applied = '0.00';
        if ($existing) {
            $applicationQuery = DB::table('pago_aplicaciones as aplicaciones')
                ->join('pagos', 'pagos.id', '=', 'aplicaciones.pago_id')
                ->where('aplicaciones.comprobante_id', $existing->id)
                ->where('aplicaciones.lado', $applicationSide)
                ->where('pagos.estado', 'REGISTRADO');
            $applied = $currentReadPayments
                ? $applicationQuery->lockForUpdate()->get(['aplicaciones.importe_aplicado'])->reduce(
                    fn (string $sum, object $application): string => bcadd($sum, (string) $application->importe_aplicado, 2),
                    '0.00',
                )
                : (string) $applicationQuery->sum('aplicaciones.importe_aplicado');
        }
        $balance = bcsub((string) $attributes['total'], $applied, 2);

        if (bccomp($balance, '0.00', 2) < 0) {
            throw ValidationException::withMessages([
                'importe' => 'La revalorizacion no puede dejar el documento por debajo del importe ya aplicado. Anula primero los movimientos financieros relacionados.',
            ]);
        }

        $status = bccomp($balance, '0.00', 2) === 0
            ? 'PAGADO'
            : (bccomp($applied, '0.00', 2) > 0 ? 'PARCIAL' : 'PENDIENTE');
        $values = [
            ...$attributes,
            'empresa_id' => $companyId,
            'origen_clave' => $originKey,
            'saldo_pendiente' => $balance,
            'estado' => $status,
        ];

        if ($existing) {
            if (! $refreshCounterpartySnapshot) {
                foreach ([
                    'contraparte_tipo_documento_snapshot',
                    'contraparte_numero_documento_snapshot',
                    'contraparte_nombre_snapshot',
                    'contraparte_direccion_snapshot',
                ] as $snapshotField) {
                    unset($values[$snapshotField]);
                }
            }
            $values['anulada_por'] = null;
            $values['anulada_at'] = null;
            $values['motivo_anulacion'] = null;

            if (! $this->documentValuesChanged($existing, $values)) {
                return (int) $existing->id;
            }

            $values['updated_at'] = now();
            DB::table('comprobantes')->where('id', $existing->id)->update($values);
            $documentId = (int) $existing->id;
            $action = 'REVALORIZAR';
        } else {
            $values['updated_at'] = now();
            $documentId = (int) DB::table('comprobantes')->insertGetId([
                ...$values,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]);
            $action = 'GENERAR';
        }

        DB::table('auditoria_eventos')->insert([
            'empresa_id' => $companyId,
            'usuario_id' => $actor->id,
            'entidad' => 'comprobantes',
            'entidad_id' => (string) $documentId,
            'accion' => $action,
            'datos_antes' => $existing ? json_encode($existing, JSON_THROW_ON_ERROR) : null,
            'datos_despues' => json_encode($values, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        return $documentId;
    }

    private function voidDocument(
        int $companyId,
        string $originKey,
        User $actor,
        string $reason,
        bool $currentReadPayments = false,
    ): void {
        $document = DB::table('comprobantes')
            ->where('empresa_id', $companyId)
            ->where('origen_clave', $originKey)
            ->lockForUpdate()
            ->first();

        if (! $document || $document->estado === 'ANULADO') {
            return;
        }

        $applicationQuery = DB::table('pago_aplicaciones as aplicacion')
            ->join('pagos as pago', 'pago.id', '=', 'aplicacion.pago_id')
            ->where('aplicacion.comprobante_id', $document->id)
            ->where('pago.estado', 'REGISTRADO');
        $hasApplications = $currentReadPayments
            ? $applicationQuery->lockForUpdate()->get(['aplicacion.pago_id'])->isNotEmpty()
            : $applicationQuery->exists();

        if ($hasApplications) {
            throw ValidationException::withMessages([
                'ticket' => 'No se puede anular una obligacion con movimientos financieros aplicados.',
            ]);
        }

        $after = [
            'estado' => 'ANULADO',
            'anulada_por' => $actor->id,
            'anulada_at' => now(),
            'motivo_anulacion' => $reason,
            'updated_at' => now(),
        ];
        DB::table('comprobantes')->where('id', $document->id)->update($after);
        DB::table('auditoria_eventos')->insert([
            'empresa_id' => $companyId,
            'usuario_id' => $actor->id,
            'entidad' => 'comprobantes',
            'entidad_id' => (string) $document->id,
            'accion' => 'ANULAR_AUTOMATICO',
            'datos_antes' => json_encode($document, JSON_THROW_ON_ERROR),
            'datos_despues' => json_encode($after, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    /** @param Collection<int, array<string, mixed>> $lines */
    private function syncDocumentDetails(int $companyId, int $documentId, Collection $lines): void
    {
        $requested = $lines
            ->map(fn (array $line): array => $this->canonicalDocumentLine($line))
            ->sortBy(fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR))
            ->values()
            ->all();
        $stored = DB::table('comprobante_detalles')
            ->where('comprobante_id', $documentId)
            ->get([
                'tipo_pollo_id',
                'descripcion',
                'cantidad_aves',
                'peso_neto_kg',
                'precio_kg',
                'subtotal',
            ])
            ->map(fn (object $line): array => $this->canonicalDocumentLine((array) $line))
            ->sortBy(fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR))
            ->values()
            ->all();

        if ($stored === $requested) {
            return;
        }

        DB::table('comprobante_detalles')->where('comprobante_id', $documentId)->delete();
        foreach ($lines as $line) {
            DB::table('comprobante_detalles')->insert([
                'comprobante_id' => $documentId,
                ...$line,
                'created_at' => now(),
            ]);
        }

        // Una rebaja de precio puede dejar una cuenta sobrepagada aunque el
        // total del comprobante mixto siga cubriendo todos los pagos.
        if ($stored !== []) {
            $this->productAccounts->assertApplicationsFit($companyId, $documentId);
        }
    }

    /** @param array<string, mixed> $line @return array<string, int|string|null> */
    private function canonicalDocumentLine(array $line): array
    {
        return [
            'tipo_pollo_id' => isset($line['tipo_pollo_id']) ? (int) $line['tipo_pollo_id'] : null,
            'descripcion' => (string) $line['descripcion'],
            'cantidad_aves' => isset($line['cantidad_aves']) ? (int) $line['cantidad_aves'] : null,
            'peso_neto_kg' => isset($line['peso_neto_kg']) ? bcadd((string) $line['peso_neto_kg'], '0', 3) : null,
            'precio_kg' => isset($line['precio_kg']) ? bcadd((string) $line['precio_kg'], '0', 4) : null,
            'subtotal' => bcadd((string) $line['subtotal'], '0', 2),
        ];
    }

    /** @param array<string, mixed> $values */
    private function documentValuesChanged(object $document, array $values): bool
    {
        foreach ($values as $field => $value) {
            $stored = $document->{$field} ?? null;
            if ($stored instanceof \DateTimeInterface) {
                $stored = $stored->format('Y-m-d H:i:s');
            }
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }
            if (($stored === null ? '' : (string) $stored) !== ($value === null ? '' : (string) $value)) {
                return true;
            }
        }

        return false;
    }

    private function companyCurrency(int $companyId): string
    {
        return (string) (DB::table('empresas')->where('id', $companyId)->value('moneda') ?: 'PEN');
    }

    /** @param Collection<int, mixed> $values */
    private function decimalSum(Collection $values, int $scale): string
    {
        return $values->reduce(
            fn (string $sum, mixed $value): string => bcadd($sum, (string) $value, $scale),
            number_format(0, $scale, '.', '')
        );
    }
}
