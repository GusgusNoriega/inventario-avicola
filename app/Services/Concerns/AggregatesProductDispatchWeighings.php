<?php

namespace App\Services\Concerns;

use App\Support\FinancialMoney;

trait AggregatesProductDispatchWeighings
{
    /** @return array{string, array<string, mixed>} */
    private function weighingProduct(object $row): array
    {
        $productId = $row->producto_despacho_id === null ? null : (int) $row->producto_despacho_id;
        $productName = (string) $row->producto_nombre_snapshot;
        $variationId = $row->variacion_producto_despacho_id === null ? null : (int) $row->variacion_producto_despacho_id;
        $variationName = trim((string) $row->variacion_nombre_snapshot);
        $variationName = $variationName !== '' ? $variationName : ($variationId === null ? null : 'Subproducto #'.$variationId);
        $productKey = json_encode([
            $productId === null ? ['snapshot', $productName] : ['id', $productId],
            $variationId !== null ? ['id', $variationId] : ($variationName === null ? ['base'] : ['snapshot', $variationName]),
        ], JSON_THROW_ON_ERROR);

        return [$productKey, [
            'product_id' => $productId,
            'product_name' => $productName,
            'variation_id' => $variationId,
            'variation_name' => $variationName,
            'display_name' => $productName.($variationName === null ? '' : ' · '.$variationName),
        ]];
    }

    /** @return array<string, mixed> */
    private function emptyTotals(): array
    {
        return [
            'weighing_count' => 0,
            'quantity' => '0',
            'read_weight_kg' => '0.000',
            'waste_weight_kg' => '0.000',
            'tare_weight_kg' => '0.000',
            'net_weight_kg' => '0.000',
            'amounts' => [],
        ];
    }

    /** @param array<string, mixed> $totals */
    private function addWeighing(array &$totals, object $row): void
    {
        $totals['weighing_count']++;
        $totals['quantity'] = bcadd($totals['quantity'], (string) $row->cantidad, 0);
        $totals['read_weight_kg'] = bcadd($totals['read_weight_kg'], (string) $row->peso_leido_kg, 3);
        $totals['waste_weight_kg'] = bcadd($totals['waste_weight_kg'], bcdiv((string) $row->merma_total_gramos, '1000', 3), 3);
        $totals['tare_weight_kg'] = bcadd($totals['tare_weight_kg'], bcdiv((string) $row->tara_gramos, '1000', 3), 3);
        $totals['net_weight_kg'] = bcadd($totals['net_weight_kg'], (string) $row->peso_neto_kg, 3);
        $currency = strtoupper((string) $row->moneda);
        $totals['amounts'][$currency] = FinancialMoney::add(
            $totals['amounts'][$currency] ?? '0.00',
            FinancialMoney::normalize($row->importe),
        );
    }

    /**
     * @param  array<string, string>  $amounts
     * @return list<array{currency: string, amount: string}>
     */
    private function amounts(array $amounts): array
    {
        ksort($amounts);

        return array_map(
            static fn (string $currency, string $amount): array => ['currency' => $currency, 'amount' => $amount],
            array_keys($amounts),
            array_values($amounts),
        );
    }
}
