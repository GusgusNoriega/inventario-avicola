<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('logos_ticket_despacho_productos', function (Blueprint $table): void {
            $table->foreignId('empresa_id')->primary()->constrained('empresas')->cascadeOnDelete();
            $table->mediumText('png_base64')->nullable();
            $table->unsignedTinyInteger('ancho_mm')->default(20);
            $table->boolean('logo_despacho_1_activo')->default(true);
            $table->boolean('logo_despacho_2_activo')->default(true);
            $table->boolean('logo_tickets_activo')->default(true);
        });

        DB::table('empresas as empresa')
            ->leftJoin('logos_ticket as logo', 'logo.empresa_id', '=', 'empresa.id')
            ->leftJoin('logos_ticket_vistas as vista', function ($join): void {
                $join->on('vista.empresa_id', '=', 'empresa.id')
                    ->where('vista.vista', '=', 'despacho_productos');
            })
            ->where(function ($query): void {
                $query->whereNotNull('logo.empresa_id')
                    ->orWhereNotNull('vista.empresa_id');
            })
            ->select([
                'empresa.id as empresa_id',
                'logo.png_base64',
                'logo.ancho_mm',
                'vista.activo as logo_productos_activo',
            ])
            ->orderBy('empresa.id')
            ->chunkById(100, function ($companies): void {
                $rows = $companies->map(static function ($company): array {
                    $enabled = (bool) ($company->logo_productos_activo ?? true);

                    return [
                        'empresa_id' => $company->empresa_id,
                        'png_base64' => $company->png_base64,
                        'ancho_mm' => $company->ancho_mm ?? 20,
                        'logo_despacho_1_activo' => $enabled,
                        'logo_despacho_2_activo' => $enabled,
                        'logo_tickets_activo' => $enabled,
                    ];
                })->all();

                DB::table('logos_ticket_despacho_productos')->insert($rows);
            }, 'empresa.id', 'empresa_id');
    }

    public function down(): void
    {
        Schema::dropIfExists('logos_ticket_despacho_productos');
    }
};
