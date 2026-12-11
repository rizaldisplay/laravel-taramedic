<?php

namespace App\Enums\Referral;

/** FHIR request-priority. */
enum ReferralPriority: string
{
    case Routine = 'routine';
    case Urgent = 'urgent';
    case Asap = 'asap';
    case Stat = 'stat';

    public function label(): string
    {
        return match ($this) {
            self::Routine => 'Biasa',
            self::Urgent => 'Segera',
            self::Asap => 'Secepatnya',
            self::Stat => 'Gawat Darurat',
        };
    }
}
