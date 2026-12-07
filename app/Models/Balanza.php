<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'sucursal_id',
    'codigo',
    'nombre',
    'modo_conexion',
    'dispositivo',
    'configuracion',
    'estado',
])]
class Balanza extends Model
{
    public const CODE_WHOLESALE_1 = 'BALANZA_1';

    public const CODE_WHOLESALE_2 = 'BALANZA_2';

    public const CODE_RETAIL_1 = 'BALANZA_MINORISTA';

    public const CODE_RETAIL_2 = 'BALANZA_MINORISTA_2';

    public const CODE_LIVE_CHICKEN_RECEPTION = 'BALANZA_RECEPCION_POLLO_VIVO';

    public const CODE_PRODUCT_DISPATCH = 'BALANZA_DESPACHO_PRODUCTOS';

    public const CODE_PRODUCT_DISPATCH_2 = 'BALANZA_DESPACHO_PRODUCTOS_2';

    public const CODE_PRODUCT_DISPATCH_2B = 'BALANZA_DESPACHO_PRODUCTOS_2B';

    public const STATUS_ACTIVE = 'ACTIVO';

    protected $table = 'balanzas';

    /** @return list<string> */
    public static function productDispatchCodes(int $station): array
    {
        return match ($station) {
            1 => [self::CODE_PRODUCT_DISPATCH],
            2 => [self::CODE_PRODUCT_DISPATCH_2, self::CODE_PRODUCT_DISPATCH_2B],
        };
    }

    public static function logicalName(string $code): ?string
    {
        return match ($code) {
            self::CODE_WHOLESALE_1 => 'Balanza 1',
            self::CODE_WHOLESALE_2 => 'Balanza 2',
            self::CODE_RETAIL_1 => 'Balanza despacho minorista',
            self::CODE_RETAIL_2 => 'Balanza despacho minorista 2',
            self::CODE_LIVE_CHICKEN_RECEPTION => 'Balanza recepción de pollo vivo',
            self::CODE_PRODUCT_DISPATCH => 'Balanza despacho de productos',
            self::CODE_PRODUCT_DISPATCH_2 => 'Balanza A · Despacho de productos 2',
            self::CODE_PRODUCT_DISPATCH_2B => 'Balanza B · Despacho de productos 2',
            default => null,
        };
    }

    /** @return BelongsTo<Sucursal, $this> */
    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /** @return HasMany<LecturaBalanza, $this> */
    public function lecturas(): HasMany
    {
        return $this->hasMany(LecturaBalanza::class);
    }

    protected function casts(): array
    {
        return [
            'configuracion' => 'array',
        ];
    }
}
