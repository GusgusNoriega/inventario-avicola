<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

#[Fillable([
    'empresa_id',
    'sucursal_id',
    'referencia_externa',
    'codigo',
    'producto_despacho_id',
    'lectura_balanza_id',
    'producto_nombre_snapshot',
    'peso_kg',
    'origen_peso',
    'recibido_at',
    'created_by',
])]
class ProductDispatchReception extends Model
{
    use SoftDeletes;

    protected $table = 'recepciones_despacho_productos';

    // Al eliminar un despacho se conserva su pesada histórica, pero la etiqueta queda libre.
    public static function activeDispatches(): Builder
    {
        return DB::table('pesadas_despacho_productos as pesada')
            ->join('tickets_despacho_productos as ticket', 'ticket.id', '=', 'pesada.ticket_despacho_producto_id')
            ->where('ticket.estado', TicketDespachoProducto::STATUS_REGISTERED);
    }

    public static function dispatchCodeQuery(string $table = 'recepciones_despacho_productos'): Builder
    {
        return self::activeDispatches()
            ->select('ticket.codigo')
            ->whereColumn('pesada.recepcion_id', $table.'.id')
            ->whereColumn('ticket.empresa_id', $table.'.empresa_id')
            ->whereColumn('ticket.sucursal_id', $table.'.sucursal_id')
            ->limit(1);
    }

    /** @return BelongsTo<ProductoDespacho, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(ProductoDespacho::class, 'producto_despacho_id');
    }

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /** @return BelongsTo<LecturaBalanza, $this> */
    public function lecturaBalanza(): BelongsTo
    {
        return $this->belongsTo(LecturaBalanza::class, 'lectura_balanza_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function casts(): array
    {
        return [
            'peso_kg' => 'decimal:3',
            'recibido_at' => 'datetime',
        ];
    }
}
