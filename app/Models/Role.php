<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['empresa_id', 'codigo', 'nombre'])]
class Role extends Model
{
    use HasFactory;

    /** @return BelongsToMany<TipoPollo, $this> */
    public function wholesalePriceProducts(): BelongsToMany
    {
        return $this->belongsToMany(TipoPollo::class, 'rol_precios_mayorista', 'rol_id', 'tipo_pollo_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(
            User::class,
            'usuario_roles',
            'rol_id',
            'usuario_id'
        )->withTimestamps();
    }

    /**
     * @return BelongsToMany<Permission, $this>
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(
            Permission::class,
            'rol_permisos',
            'rol_id',
            'permiso_id'
        )->withTimestamps();
    }
}
