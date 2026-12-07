<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets_despacho', function (Blueprint $table) {
            $table->index(['codigo', 'jornada_id'], 'despacho_codigo_jornada_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tickets_despacho', function (Blueprint $table) {
            $table->dropIndex('despacho_codigo_jornada_idx');
        });
    }
};
