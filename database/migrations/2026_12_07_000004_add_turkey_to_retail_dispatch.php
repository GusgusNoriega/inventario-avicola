<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tipos_pollo')->updateOrInsert(
            ['codigo' => 'PAVO'],
            [
                'nombre' => 'Pavo',
                // Se habilita de forma explícita en Despacho minorista, no en los despachos generales.
                'permite_despacho' => false,
                'precio_fuente_tipo_pollo_id' => null,
                'estado' => 'ACTIVO',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        // Las claves foráneas impiden borrar el tipo si ya se usó en precios o tickets.
        DB::table('tipos_pollo')->where('codigo', 'PAVO')->delete();
    }
};
