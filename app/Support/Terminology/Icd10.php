<?php

namespace App\Support\Terminology;

/**
 * Kode ICD-10 untuk SATUSEHAT (Condition.code, system http://hl7.org/fhir/sid/icd-10).
 * Kode dikirim tanpa tanda dagger/asterisk dan dengan titik (A00.0).
 */
final class Icd10
{
    public const SYSTEM = 'http://hl7.org/fhir/sid/icd-10';

    public const TERMINOLOGI_WHO = 'ICD-10-WHO';

    public const TERMINOLOGI = [self::TERMINOLOGI_WHO, 'ICD-10-IM'];

    public const VERSI_DEFAULT = 'ICD10_2010';

    public const POLA_VERSI = '/^[A-Za-z0-9_.\-]{1,20}$/';

    private const POLA = '/^[A-Z][0-9]{2}(\.[0-9A-Z]{1,2})?$/';

    /** "a00.0 ", "A000", "A17.0†", "G01*" -> "A00.0", "A00.0", "A17.0", "G01" */
    public static function normalize(?string $kode): string
    {
        $k = strtoupper((string) preg_replace('/[\s*†+]/u', '', (string) $kode));
        if (preg_match('/^([A-Z][0-9]{2})([0-9A-Z]{1,2})$/', $k, $m)) {
            $k = $m[1].'.'.$m[2];
        }

        return $k;
    }

    public static function isValid(?string $kode): bool
    {
        return preg_match(self::POLA, (string) $kode) === 1;
    }

    /** Kode kategori 3 karakter (A00); bila punya subkode, yang lebih spesifik sebaiknya dipakai. */
    public static function isKategori(?string $kode): bool
    {
        return preg_match('/^[A-Z][0-9]{2}$/', (string) $kode) === 1;
    }
}
