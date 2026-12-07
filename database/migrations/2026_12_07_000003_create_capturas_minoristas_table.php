<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('capturas_minoristas', function (Blueprint $table) {
            $table->uuid('captura_id')->primary();
            $table->foreignId('ticket_id')->constrained('tickets_despacho')->cascadeOnDelete();
            $table->unsignedInteger('numero');
            $table->unique(['ticket_id', 'numero']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('capturas_minoristas');
    }
};
