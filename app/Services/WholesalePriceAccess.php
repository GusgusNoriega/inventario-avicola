<?php

namespace App\Services;

use App\Models\ListaPrecio;
use App\Models\TipoPollo;
use App\Models\User;
use Illuminate\Support\Collection;

final class WholesalePriceAccess
{
    // El beneficiado puede figurar en tickets históricos.
    public const PRODUCTS = [
        TipoPollo::CHICKEN_LIVE,
        TipoPollo::CHICKEN_DRESSED,
        TipoPollo::TURKEY,
        TipoPollo::CHICKEN_PROCESSED,
    ];

    /** @return Collection<int, TipoPollo> */
    public static function allowed(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }

        return TipoPollo::query()
            ->whereIn('codigo', self::PRODUCTS)
            ->whereIn('id', $user->roles()
                ->where('roles.empresa_id', $user->empresa_id)
                ->join('rol_precios_mayorista as acceso', 'acceso.rol_id', '=', 'roles.id')
                ->select('acceso.tipo_pollo_id')->toBase())
            ->get()->keyBy('id');
    }

    /** Resolve only authorized sale prices for the wholesale directory page. */
    public static function clientDefaults(?User $user, Collection $clients): void
    {
        $types = self::allowed($user)->where('estado', TipoPollo::STATUS_ACTIVE)
            ->where('codigo', '!=', TipoPollo::CHICKEN_PROCESSED);
        if ($types->isEmpty()) {
            return;
        }

        $general = ListaPrecio::query()
            ->where('empresa_id', $user->empresa_id)->whereNull('tercero_id')
            ->where('operacion', ListaPrecio::OPERATION_SALE)->where('estado', ListaPrecio::STATUS_ACTIVE)
            ->first()?->preciosVigentes->keyBy('tipo_pollo_id') ?? collect();

        foreach ($clients as $client) {
            $specific = $client->listasPrecios->first()?->preciosVigentes->keyBy('tipo_pollo_id') ?? collect();
            $client->setAttribute('_dispatch_prices', $types->mapWithKeys(function (TipoPollo $type) use ($specific, $general) {
                $id = $type->priceSourceTypeId();

                return [$type->codigo => ($specific->get($id) ?? $general->get($id))?->precio_kg];
            })->all());
        }
    }
}
