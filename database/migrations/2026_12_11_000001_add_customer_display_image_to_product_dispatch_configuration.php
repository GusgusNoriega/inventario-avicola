<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuraciones_despacho_productos', function (Blueprint $table): void {
            $table->string('imagen_pantalla_cliente_path', 255)
                ->nullable()
                ->after('titulo_pantalla_cliente');
        });
    }

    public function down(): void
    {
        Schema::table('configuraciones_despacho_productos', function (Blueprint $table): void {
            $table->dropColumn('imagen_pantalla_cliente_path');
        });
    }
};
