<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('configuraciones_despacho_productos', function (Blueprint $table): void {
            $table->boolean('productos_recepcion_rapidos_configurados')
                ->default(false)
                ->after('producto_rapido_4_id');
            $table->foreignId('producto_recepcion_rapido_1_id')
                ->nullable()
                ->constrained('productos_despacho', 'id', 'fk_cdpr_recepcion_producto_1')
                ->nullOnDelete();
            $table->foreignId('producto_recepcion_rapido_2_id')
                ->nullable()
                ->constrained('productos_despacho', 'id', 'fk_cdpr_recepcion_producto_2')
                ->nullOnDelete();
            $table->foreignId('producto_recepcion_rapido_3_id')
                ->nullable()
                ->constrained('productos_despacho', 'id', 'fk_cdpr_recepcion_producto_3')
                ->nullOnDelete();
            $table->foreignId('producto_recepcion_rapido_4_id')
                ->nullable()
                ->constrained('productos_despacho', 'id', 'fk_cdpr_recepcion_producto_4')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('configuraciones_despacho_productos', function (Blueprint $table): void {
            $table->dropForeign('fk_cdpr_recepcion_producto_1');
            $table->dropForeign('fk_cdpr_recepcion_producto_2');
            $table->dropForeign('fk_cdpr_recepcion_producto_3');
            $table->dropForeign('fk_cdpr_recepcion_producto_4');
            $table->dropColumn([
                'productos_recepcion_rapidos_configurados',
                'producto_recepcion_rapido_1_id',
                'producto_recepcion_rapido_2_id',
                'producto_recepcion_rapido_3_id',
                'producto_recepcion_rapido_4_id',
            ]);
        });
    }
};
