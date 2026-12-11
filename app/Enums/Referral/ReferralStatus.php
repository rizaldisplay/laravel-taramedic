<?php

namespace App\Enums\Referral;

/**
 * Status kerja rujukan + padanan FHIR ServiceRequest.status.
 * Ditolak/dibatalkan = revoked; diterima masih active (layanan berjalan); selesai = completed.
 */
enum ReferralStatus: string
{
    case Menunggu = 'menunggu';
    case Diterima = 'diterima';
    case Selesai = 'selesai';
    case Ditolak = 'ditolak';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::Menunggu => 'Menunggu',
            self::Diterima => 'Diterima',
            self::Selesai => 'Selesai',
            self::Ditolak => 'Ditolak',
            self::Dibatalkan => 'Dibatalkan',
        };
    }

    public function fhir(): string
    {
        return match ($this) {
            self::Menunggu, self::Diterima => 'active',
            self::Selesai => 'completed',
            self::Ditolak, self::Dibatalkan => 'revoked',
        };
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Selesai, self::Ditolak, self::Dibatalkan], true);
    }

    /** Transisi yang diizinkan per arah. @return list<self> */
    public function next(ReferralDirection $arah): array
    {
        return match ($this) {
            self::Menunggu => $arah === ReferralDirection::Keluar
                ? [self::Diterima, self::Ditolak, self::Dibatalkan]
                : [self::Diterima, self::Ditolak],
            self::Diterima => [self::Selesai],
            default => [],
        };
    }

    /** @return list<string> */
    public static function riwayat(): array
    {
        return [self::Selesai->value, self::Ditolak->value, self::Dibatalkan->value];
    }
}
