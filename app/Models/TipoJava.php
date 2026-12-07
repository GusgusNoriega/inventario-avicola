<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['codigo', 'nombre', 'peso_kg', 'estado'])]
class TipoJava extends Model
{
    public const TURKEY_CAGE_CODE = 'JAVA_PAVO_900';

    protected $table = 'tipos_java';

    protected function casts(): array
    {
        return [
            'peso_kg' => 'decimal:3',
        ];
    }
}
