<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
    protected $table = 'recepciones_despacho_productos';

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
