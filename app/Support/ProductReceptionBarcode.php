<?php

namespace App\Support;

use RuntimeException;

final class ProductReceptionBarcode
{
    public static function forId(int $ticketId): string
    {
        if ($ticketId < 1 || $ticketId > 9_999_999_999) {
            throw new RuntimeException('El número del ticket excede el espacio disponible para el código EAN-13.');
        }

        // El prefijo 99 identifica internamente las etiquetas de recepción.
        $payload = '99'.str_pad((string) $ticketId, 10, '0', STR_PAD_LEFT);
        $sum = 0;
        for ($index = 0; $index < 12; $index++) {
            $sum += (int) $payload[$index] * ($index % 2 === 0 ? 1 : 3);
        }

        return $payload.(string) ((10 - ($sum % 10)) % 10);
    }

    public static function ticketId(string $barcode): ?int
    {
        if (! preg_match('/^99[0-9]{11}$/D', $barcode)) {
            return null;
        }

        $id = (int) substr($barcode, 2, 10);

        return $id > 0 && self::forId($id) === $barcode ? $id : null;
    }
}
