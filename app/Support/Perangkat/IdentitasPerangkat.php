<?php

namespace App\Support\Perangkat;

use Illuminate\Http\Request;

/**
 * Identitas perangkat untuk sesi login.
 *
 * Frontend mengirim `X-Device-Id` (UUID acak yang disimpan di browser). Bila tidak ada
 * atau formatnya tidak wajar, dipakai sidik md5(user agent + IP) seperti sebelumnya.
 * Ini bukan kontrol keamanan yang kuat (bisa dihapus pengguna); penghentian akses yang
 * pasti tetap lewat menonaktifkan akun.
 */
final class IdentitasPerangkat
{
    private const POLA_ID = '/^[A-Za-z0-9-]{8,64}$/';

    public static function id(Request $request): string
    {
        $header = (string) $request->header('X-Device-Id', '');

        return preg_match(self::POLA_ID, $header) === 1
            ? $header
            : md5($request->userAgent().$request->ip());
    }

    public static function nama(Request $request): string
    {
        $nama = trim(strip_tags((string) $request->header('X-Device-Name', '')));

        return mb_substr($nama !== '' ? $nama : UserAgent::parse($request->userAgent())['nama'], 0, 100);
    }

    /** Sidik pendek untuk ditampilkan; device_id asli tidak pernah dikirim ke klien. */
    public static function sidik(?string $deviceId): string
    {
        return strtoupper(substr(hash('sha256', (string) $deviceId), 0, 10));
    }
}
