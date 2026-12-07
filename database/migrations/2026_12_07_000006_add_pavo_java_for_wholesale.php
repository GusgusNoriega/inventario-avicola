<?php

use App\Models\TipoJava;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('tipos_java')->updateOrInsert(
            ['codigo' => TipoJava::TURKEY_CAGE_CODE],
            [
                'nombre' => 'Java pavo 9.00 kg',
                'peso_kg' => 9.000,
                // Solo el catálogo y el registro del mayorista principal la habilitan.
                'estado' => 'INACTIVO',
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }

    public function down(): void
    {
        // La llave foránea impide borrarla si ya se usó en una pesada.
        DB::table('tipos_java')->where('codigo', TipoJava::TURKEY_CAGE_CODE)->delete();
    }
};
