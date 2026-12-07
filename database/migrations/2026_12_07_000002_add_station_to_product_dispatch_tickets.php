<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets_despacho_productos', function (Blueprint $table): void {
            $table->unsignedTinyInteger('puesto')->default(1);
        });

        DB::table('modulos_sistema')->insertOrIgnore([
            'codigo' => 'MODULO_DESPACHO_PRODUCTOS_2',
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('modulos_sistema')->where('codigo', 'MODULO_DESPACHO_PRODUCTOS_2')->delete();
        Schema::table('tickets_despacho_productos', function (Blueprint $table): void {
            $table->dropColumn('puesto');
        });
    }
};
