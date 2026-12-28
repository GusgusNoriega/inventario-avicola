<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            // Sin valor por defecto. Los movimientos anteriores conservan su origen sin clasificar.
            $table->unsignedTinyInteger('estacion_minorista')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            $table->dropColumn('estacion_minorista');
        });
    }
};
