<?php

namespace App\Support\Terminology;

/**
 * Kode LOINC: 1–5 digit + "-" + check digit (algoritma Mod 10 resmi LOINC, setara Luhn).
 * Contoh valid: 24648-8, 36643-5.
 */
final class Loinc
{
    public const SYSTEM = 'http://loinc.org';

    public static function isValid(?string $code): bool
    {
        if ($code === null || ! preg_match('/^(\d{1,5})-(\d)$/', $code, $m)) {
            return false;
        }

        return self::checkDigit($m[1]) === (int) $m[2];
    }

    public static function checkDigit(string $digits): int
    {
        $sum = 0;
        $double = true; // digit paling kanan digandakan
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $d = (int) $digits[$i];
            if ($double) {
                $d *= 2;
                $d = intdiv($d, 10) + $d % 10;
            }
            $sum += $d;
            $double = ! $double;
        }

        return (10 - $sum % 10) % 10;
    }
}
