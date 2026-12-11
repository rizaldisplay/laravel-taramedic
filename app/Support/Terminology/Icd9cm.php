<?php

namespace App\Support\Terminology;

/** ICD-9-CM prosedur (Procedure.code SATUSEHAT): 2 digit + desimal opsional, mis. 89.7, 93.94. */
final class Icd9cm
{
    public const SYSTEM = 'http://hl7.org/fhir/sid/icd-9-cm';

    private const POLA = '/^\d{2}(\.\d{1,2})?$/';

    /** " 8944 " -> "89.44", "897" -> "89.7" */
    public static function normalize(?string $kode): string
    {
        $k = preg_replace('/\s+/', '', (string) $kode);
        if (preg_match('/^(\d{2})(\d{1,2})$/', $k, $m)) {
            $k = $m[1].'.'.$m[2];
        }

        return $k;
    }

    public static function isValid(?string $kode): bool
    {
        return preg_match(self::POLA, (string) $kode) === 1;
    }
}
