<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            // NULL conserva la distinción entre cobros históricos y los que ya indican su cuenta.
            $table->string('cuenta_cliente', 10)->nullable()->after('cliente_id');
        });
    }

    public function down(): void
    {
        Schema::table('pagos', function (Blueprint $table): void {
            $table->dropColumn('cuenta_cliente');
        });
    }
};
