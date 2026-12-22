<?php

namespace App\Support;

final class WhatsAppPhone
{
    public const PATTERN = '/^(?:9[0-9]{8}|[1-9][0-9]{9,14})$/D';

    public static function clean(string $phone): string
    {
        return preg_replace('/^\+|[\s()\-]/', '', trim($phone));
    }

    public static function international(?string $phone): ?string
    {
        $digits = self::clean((string) $phone);
        if (! preg_match(self::PATTERN, $digits)) {
            return null;
        }

        return strlen($digits) === 9 ? '51'.$digits : $digits;
    }
}
