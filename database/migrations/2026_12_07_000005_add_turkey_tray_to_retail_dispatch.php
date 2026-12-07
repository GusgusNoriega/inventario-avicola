<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tipos_bandeja')->updateOrInsert(
            ['codigo' => 'JABA_PAVO_9KG'],
            [
                'nombre' => 'Jaba para pavo',
                'peso_kg' => 9.000,
                'capacidad_aves' => 1,
                'estado' => 'ACTIVO',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        // La llave foránea impide borrarla si ya se registró en una pesada.
        DB::table('tipos_bandeja')->where('codigo', 'JABA_PAVO_9KG')->delete();
    }
};
