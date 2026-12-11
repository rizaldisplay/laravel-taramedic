<?php

namespace App\Enums\Referral;

enum ReferralDirection: string
{
    case Masuk = 'masuk';
    case Keluar = 'keluar';

    public function label(): string
    {
        return $this === self::Masuk ? 'Rujukan Masuk' : 'Rujukan Keluar';
    }
}
