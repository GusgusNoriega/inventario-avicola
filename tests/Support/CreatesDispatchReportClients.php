<?php

namespace Tests\Support;

use App\Models\Tercero;
use App\Models\TerceroRole;
use App\Models\User;

trait CreatesDispatchReportClients
{
    private function createReportClient(string $name, string $document, ?User $owner = null): Tercero
    {
        $client = Tercero::query()->create([
            'empresa_id' => ($owner ?? $this->user)->empresa_id,
            'tipo_documento' => 'RUC',
            'numero_documento' => $document,
            'nombre_razon_social' => $name,
            'direccion' => 'Mercado',
            'estado' => Tercero::STATUS_ACTIVE,
        ]);
        $client->roles()->create(['rol' => TerceroRole::CLIENT]);

        return $client;
    }
}
