<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets_despacho_productos', function (Blueprint $table): void {
            $table->string('referencia_camion', 60)->nullable();
        });

        Schema::table('pesadas_despacho_productos', function (Blueprint $table): void {
            // Una etiqueta puede figurar en tickets eliminados y en un solo despacho vigente.
            $table->foreignId('recepcion_id')
                ->nullable()
                ->constrained('recepciones_despacho_productos')
                ->restrictOnDelete();
            $table->index(['recepcion_id', 'ticket_despacho_producto_id'], 'pdp_recepcion_ticket_index');
        });
    }

    public function down(): void
    {
        Schema::table('pesadas_despacho_productos', function (Blueprint $table): void {
            $table->dropForeign(['recepcion_id']);
            $table->dropIndex('pdp_recepcion_ticket_index');
            $table->dropColumn('recepcion_id');
        });

        Schema::table('tickets_despacho_productos', function (Blueprint $table): void {
            $table->dropColumn('referencia_camion');
        });
    }
};
