<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MODULE = 'MODULO_LOGO_TICKETS';

    public function up(): void
    {
        Schema::create('logos_ticket', function (Blueprint $table): void {
            $table->foreignId('empresa_id')->primary()->constrained('empresas')->cascadeOnDelete();
            $table->mediumText('png_base64')->nullable();
            $table->unsignedTinyInteger('ancho_mm');
        });

        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        DB::table('permisos')->insertOrIgnore([
            'codigo' => self::MODULE, 'descripcion' => 'Logo de tickets', ...$timestamps,
        ]);
        DB::table('modulos_sistema')->insertOrIgnore([
            'codigo' => self::MODULE, 'activo' => true, ...$timestamps,
        ]);
    }

    public function down(): void
    {
        DB::table('modulos_sistema')->where('codigo', self::MODULE)->delete();
        $permission = DB::table('permisos')->where('codigo', self::MODULE);
        DB::table('rol_permisos')->where('permiso_id', $permission->value('id'))->delete();
        $permission->delete();
        Schema::dropIfExists('logos_ticket');
    }
};
