<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuraciones_despacho_productos', function (Blueprint $table): void {
            $table->string('etiqueta_recepcion_nombre', 32)->nullable();
            $table->decimal('etiqueta_recepcion_alto_logo_mm', 3, 1)->default(18);
            $table->decimal('etiqueta_recepcion_alto_codigo_mm', 3, 1)->default(20.7);
        });
    }

    public function down(): void
    {
        Schema::table('configuraciones_despacho_productos', function (Blueprint $table): void {
            $table->dropColumn([
                'etiqueta_recepcion_nombre',
                'etiqueta_recepcion_alto_logo_mm',
                'etiqueta_recepcion_alto_codigo_mm',
            ]);
        });
    }
};
