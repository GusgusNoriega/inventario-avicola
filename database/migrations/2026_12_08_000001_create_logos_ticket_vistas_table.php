<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('logos_ticket_vistas', function (Blueprint $table): void {
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('vista', 40);
            $table->boolean('activo')->default(true);
            $table->primary(['empresa_id', 'vista']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('logos_ticket_vistas');
    }
};
