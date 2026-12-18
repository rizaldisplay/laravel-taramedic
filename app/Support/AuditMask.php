<?php

namespace App\Support;

/**
 * Penyamaran nilai di jejak audit: nomor identitas & kontak tidak disimpan utuh, cukup bisa
 * dikenali (4 karakter awal/akhir). Kolom lain disimpan apa adanya agar perubahan bisa dibuktikan.
 */
final class AuditMask
{
    private const IDENTITAS = ['nik', 'nomor_paspor', 'nomor_kk'];

    private const KONTAK = ['nomor_hp', 'nomor_hp_kontak_darurat'];

    /**
     * @param  array<string, array{sebelum: mixed, sesudah: mixed}>  $perubahan
     * @return array<string, array{sebelum: mixed, sesudah: mixed}>
     */
    public static function perubahan(array $perubahan): array
    {
        foreach ($perubahan as $kolom => $nilai) {
            $perubahan[$kolom] = [
                'sebelum' => self::nilai($kolom, $nilai['sebelum'] ?? null),
                'sesudah' => self::nilai($kolom, $nilai['sesudah'] ?? null),
            ];
        }

        return $perubahan;
    }

    public static function nilai(string $kolom, mixed $nilai): mixed
    {
        if ($nilai === null || $nilai === '') {
            return $nilai;
        }
        if (in_array($kolom, self::IDENTITAS, true)) {
            return Mask::identity((string) $nilai);
        }
        if (in_array($kolom, self::KONTAK, true)) {
            return Mask::phone((string) $nilai);
        }

        return $nilai;
    }
}
