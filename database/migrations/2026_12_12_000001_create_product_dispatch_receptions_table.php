<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recepciones_despacho_productos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('empresa_id')
                ->constrained('empresas', 'id', 'fk_rdp_empresa')
                ->restrictOnDelete();
            $table->foreignId('sucursal_id')
                ->constrained('sucursales', 'id', 'fk_rdp_sucursal')
                ->restrictOnDelete();
            $table->uuid('referencia_externa');
            $table->string('codigo', 30)->nullable();
            $table->foreignId('producto_despacho_id')
                ->constrained('productos_despacho', 'id', 'fk_rdp_producto')
                ->restrictOnDelete();
            $table->foreignId('lectura_balanza_id')
                ->nullable()
                ->unique('recepcion_producto_lectura_unique')
                ->constrained('lecturas_balanza', 'id', 'fk_rdp_lectura')
                ->nullOnDelete();
            $table->string('producto_nombre_snapshot', 120);
            $table->decimal('peso_kg', 12, 3);
            $table->string('origen_peso', 40);
            $table->timestamp('recibido_at');
            $table->foreignId('created_by')
                ->constrained('usuarios', 'id', 'fk_rdp_created_by')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['empresa_id', 'referencia_externa'],
                'recepcion_producto_empresa_referencia_unique',
            );
            $table->unique(
                ['empresa_id', 'codigo'],
                'recepcion_producto_empresa_codigo_unique',
            );
            $table->index(
                ['sucursal_id', 'recibido_at'],
                'recepcion_producto_sucursal_fecha_index',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recepciones_despacho_productos');
    }
};
