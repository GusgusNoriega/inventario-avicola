<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enlaces_reportes_despacho', function (Blueprint $table): void {
            $table->char('token_hash', 64)->primary();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('sucursal_id')->constrained('sucursales')->cascadeOnDelete();
            $table->foreignId('cliente_id')->constrained('terceros')->cascadeOnDelete();
            $table->unsignedTinyInteger('puesto');
            $table->date('desde');
            $table->date('hasta');
            $table->unsignedBigInteger('ultimo_ticket_id');
            $table->char('version', 64);
            $table->timestamp('vence_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enlaces_reportes_despacho');
    }
};
