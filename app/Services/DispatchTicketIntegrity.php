<?php

namespace App\Services;

use App\Models\Pesada;
use App\Models\TicketDespacho;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class DispatchTicketIntegrity
{
    // The caller holds the company lock. Include codes moved to another operating day.
    public static function nextCode(int $branchId, string $prefix): string
    {
        $last = DB::table('tickets_despacho as t')
            ->join('jornadas_operativas as j', 'j.id', '=', 't.jornada_id')
            ->where('j.sucursal_id', $branchId)
            ->where('t.codigo', 'like', $prefix.'%')
            ->pluck('t.codigo')
            ->map(static function (string $code) use ($prefix): int {
                $suffix = substr($code, strlen($prefix));

                return ctype_digit($suffix) ? (int) $suffix : 0;
            })->max();

        return $prefix.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
    }

    public static function register(int $companyId, User $actor, string $draftId, Closure $register): array
    {
        try {
            return $register();
        } catch (ValidationException $error) {
            // Log after rollback so the conflict survives the failed registration.
            if (isset($error->errors()['draft_id'])) {
                self::audit($companyId, $actor, 'borradores_despacho', $draftId, 'CONFLICTO_BORRADOR', [
                    'motivo' => $error->errors()['draft_id'][0],
                ]);
            }
            throw $error;
        }
    }

    public static function verifyWeights(array $row, int $index, float $tare, float $net): void
    {
        foreach (['expected_tare_kg' => $tare, 'expected_net_kg' => $net] as $key => $weight) {
            if (isset($row[$key]) && round((float) $row[$key], 3) !== $weight) {
                throw ValidationException::withMessages([
                    "weighings.{$index}.{$key}" => 'La tara o el peso neto cambió. Revisa la pesada y la configuración antes de registrar.',
                ]);
            }
        }
    }

    public static function confirm(
        int $companyId, User $actor, TicketDespacho $ticket, array $data, int $station, bool $existing,
        bool $printRequested = false
    ): void {
        $reference = [
            'estacion' => $station,
            'solicitud' => self::fingerprint($data),
            'registro' => self::snapshot($ticket),
        ];

        if ($existing) {
            $original = self::original($companyId, $ticket);
            if (self::ordered($original ?? []) !== self::ordered($reference) || $ticket->estado !== TicketDespacho::STATUS_CLOSED) {
                throw ValidationException::withMessages([
                    'draft_id' => "El borrador ya pertenece a {$ticket->codigo} y no se pudo confirmar que sea idéntico. Revisa el ticket guardado antes de crear uno nuevo.",
                ]);
            }
        } else {
            self::audit($companyId, $actor, 'tickets_despacho', $ticket->id, 'REGISTRAR_DESPACHO', $reference);
        }

        if ($printRequested) {
            self::audit($companyId, $actor, 'tickets_despacho', $ticket->id, 'SOLICITAR_IMPRESION', [
                'codigo' => $ticket->codigo, 'estacion' => $station, 'automatica' => true,
            ]);
        }
    }

    public static function printable(
        int $companyId, int $branchId, User $actor, int $id, string $draftId, int $station
    ): TicketDespacho {
        $ticket = DB::transaction(function () use ($companyId, $branchId, $actor, $id, $draftId, $station) {
            $ticket = TicketDespacho::query()
                ->whereKey($id)
                ->where('referencia_externa', $draftId)
                ->whereNull('modulo_origen')
                ->where('canal', $station ? TicketDespacho::CHANNEL_RETAIL : TicketDespacho::CHANNEL_WHOLESALE)
                ->whereHas('jornada', fn ($query) => $query->where('sucursal_id', $branchId))
                ->lockForUpdate()->firstOrFail();
            $original = self::original($companyId, $ticket);
            abort_if($original && $original['estacion'] !== $station, 404);
            $ticket->load([
                'jornada', 'clienteDestino', 'almacenDestino', 'vehiculoEntrega', 'conductorEntrega',
                'pesadas' => fn ($query) => $query->orderBy('numero'),
                'pesadas.tipoPollo',
                ...($station ? ['precios.tipoPollo', 'pesadas.tipoBandeja', 'pesadas.ajustePesoMinorista'] : []),
            ]);
            $valid = $original && $ticket->estado === TicketDespacho::STATUS_CLOSED
                && $ticket->pesadas->isNotEmpty()
                && $ticket->pesadas->every(fn ($row) => $row->estado === Pesada::STATUS_ACTIVE)
                && $original['registro'] === self::snapshot($ticket);

            self::audit($companyId, $actor, 'tickets_despacho', $id,
                $valid ? 'SOLICITAR_IMPRESION' : 'BLOQUEAR_IMPRESION',
                ['codigo' => $ticket->codigo, 'estacion' => $station, 'automatica' => false]);

            return $valid ? $ticket : null;
        }, 3);

        if (! $ticket) {
            throw ValidationException::withMessages([
                'ticket' => 'El ticket cambió, fue anulado o es anterior a la verificación. Revisa el original en Gestión de pesadas antes de reimprimir.',
            ]);
        }

        return $ticket;
    }

    private static function original(int $companyId, TicketDespacho $ticket): ?array
    {
        $json = DB::table('auditoria_eventos')
            ->where('empresa_id', $companyId)->where('entidad', 'tickets_despacho')
            ->where('entidad_id', (string) $ticket->id)->where('accion', 'REGISTRAR_DESPACHO')
            ->value('datos_despues');

        return $json ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    private static function snapshot(TicketDespacho $ticket): string
    {
        return self::fingerprint([
            $ticket->codigo, $ticket->referencia_externa, $ticket->tipo_operacion,
            (int) $ticket->jornada_id, $ticket->cerrado_at?->getTimestamp(),
            (int) $ticket->cliente_destino_id, (int) $ticket->almacen_destino_id,
            $ticket->clienteDestino?->nombre_razon_social, $ticket->almacenDestino?->nombre,
            $ticket->vehiculoEntrega?->placa, $ticket->conductorEntrega?->nombre_completo,
            (int) $ticket->vehiculo_entrega_id, (int) $ticket->conductor_entrega_id,
            (bool) $ticket->asignacion_transporte_posterior,
            $ticket->pesadas->sortBy('numero')->map(fn ($row) => $row->getRawOriginal())->values()->all(),
            $ticket->canal === TicketDespacho::CHANNEL_RETAIL
                ? $ticket->precios->sortBy('tipo_pollo_id')->pluck('precio_kg', 'tipo_pollo_id')->all()
                : [],
        ]);
    }

    private static function fingerprint(array $data): string
    {
        // Object key order is immaterial, but the order of the weighings matters.
        return hash('sha256', json_encode(self::ordered($data), JSON_THROW_ON_ERROR));
    }

    private static function ordered(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::ordered($value);
            }
        }

        return $data;
    }

    private static function audit(
        int $companyId, User $actor, string $entity, int|string $id, string $action, array $data
    ): void {
        DB::table('auditoria_eventos')->insert([
            'empresa_id' => $companyId, 'usuario_id' => $actor->id, 'entidad' => $entity,
            'entidad_id' => (string) $id, 'accion' => $action,
            'datos_despues' => json_encode($data, JSON_THROW_ON_ERROR),
            'direccion_ip' => request()->ip(), 'created_at' => now(),
        ]);
    }
}
