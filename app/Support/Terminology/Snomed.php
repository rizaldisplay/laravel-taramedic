<?php

namespace App\Support\Terminology;

/**
 * SNOMED CT concept id: 6–18 digit, partisi konsep "00"/"10" (digit ke-2 & ke-3 dari kanan),
 * digit terakhir = check digit Verhoeff. Contoh valid: 51185008 (Thoracic structure).
 */
final class Snomed
{
    public const SYSTEM = 'http://snomed.info/sct';

    private const D = [
        [0, 1, 2, 3, 4, 5, 6, 7, 8, 9], [1, 2, 3, 4, 0, 6, 7, 8, 9, 5],
        [2, 3, 4, 0, 1, 7, 8, 9, 5, 6], [3, 4, 0, 1, 2, 8, 9, 5, 6, 7],
        [4, 0, 1, 2, 3, 9, 5, 6, 7, 8], [5, 9, 8, 7, 6, 0, 4, 3, 2, 1],
        [6, 5, 9, 8, 7, 1, 0, 4, 3, 2], [7, 6, 5, 9, 8, 2, 1, 0, 4, 3],
        [8, 7, 6, 5, 9, 3, 2, 1, 0, 4], [9, 8, 7, 6, 5, 4, 3, 2, 1, 0],
    ];

    private const P = [
        [0, 1, 2, 3, 4, 5, 6, 7, 8, 9], [1, 5, 7, 6, 2, 8, 3, 0, 9, 4],
        [5, 8, 0, 3, 7, 9, 6, 1, 4, 2], [8, 9, 1, 6, 0, 4, 3, 5, 2, 7],
        [9, 4, 5, 3, 1, 2, 6, 8, 7, 0], [4, 2, 8, 6, 5, 7, 3, 9, 0, 1],
        [2, 7, 9, 3, 8, 0, 6, 4, 1, 5], [7, 0, 4, 6, 9, 1, 3, 2, 5, 8],
    ];

    public static function isConceptId(?string $id): bool
    {
        if ($id === null || ! preg_match('/^[1-9]\d{5,17}$/', $id)) {
            return false;
        }
        if (! in_array(substr($id, -3, 2), ['00', '10'], true)) {
            return false;
        }

        $c = 0;
        foreach (array_reverse(str_split($id)) as $i => $digit) {
            $c = self::D[$c][self::P[$i % 8][(int) $digit]];
        }

        return $c === 0;
    }
}
