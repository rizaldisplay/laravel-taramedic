<?php

namespace App\Listeners;

use App\Enums\Referral\ReferralDirection;
use App\Enums\Referral\ReferralStatus;
use App\Events\VisitRegistered;
use App\Models\Referral;

/**
 * Pasien rujukan masuk yang didaftarkan kunjungannya di unit penerima = rujukan diterima
 * dan ditautkan ke kunjungan tersebut. Hanya rujukan 30 hari terakhir yang masih menunggu.
 */
class AcceptIncomingReferral
{
    public const MASA_BERLAKU_HARI = 30;

    public function handle(VisitRegistered $event): void
    {
        $visit = $event->visit;

        $referral = Referral::query()
            ->where('arah', ReferralDirection::Masuk->value)
            ->where('status', ReferralStatus::Menunggu->value)
            ->where('patient_id', $visit->patient_id)
            ->where('poli_id', $visit->poli_id)
            ->whereDate('tanggal_diterima', '>=', $visit->visit_date->copy()->subDays(self::MASA_BERLAKU_HARI))
            ->latest('tanggal_diterima')
            ->first();

        $referral?->update([
            'status' => ReferralStatus::Diterima,
            'visit_id' => $visit->id,
            'updated_by' => $event->registeredBy,
        ]);
    }
}
