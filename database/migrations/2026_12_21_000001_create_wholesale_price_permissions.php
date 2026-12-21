<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const MODULE = 'MODULO_REPORTE_MAYORISTA_1';

    public function up(): void
    {
        Schema::create('rol_precios_mayorista', function (Blueprint $table): void {
            $table->foreignId('rol_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('tipo_pollo_id')->constrained('tipos_pollo')->cascadeOnDelete();
            $table->primary(['rol_id', 'tipo_pollo_id']);
        });

        DB::table('permisos')->insertOrIgnore([
            'codigo' => self::MODULE,
            'descripcion' => 'Reporte de despacho mayorista 1',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('modulos_sistema')->insertOrIgnore([
            'codigo' => self::MODULE,
            'activo' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Conservar la impresión de pavo de los puestos que ya operaban o reimprimían.
        $turkey = DB::table('tipos_pollo')->where('codigo', 'PAVO')->value('id');
        if ($turkey) {
            $roles = DB::table('roles')->where('codigo', 'ADMINISTRADOR')
                ->orWhereIn('id', DB::table('rol_permisos as rp')
                    ->join('permisos as p', 'p.id', '=', 'rp.permiso_id')
                    ->whereIn('p.codigo', ['MODULO_DESPACHO_MAYORISTA', 'MODULO_GESTION_PESADAS'])
                    ->select('rp.rol_id'))
                ->pluck('id');

            DB::table('rol_precios_mayorista')->insert($roles->map(fn ($id) => [
                'rol_id' => $id, 'tipo_pollo_id' => $turkey,
            ])->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rol_precios_mayorista');
        DB::table('modulos_sistema')->where('codigo', self::MODULE)->delete();
        DB::table('permisos')->where('codigo', self::MODULE)->delete();
    }
};
