<?php

namespace App\Actions\Referral;

use App\Enums\Referral\ReferralDirection;
use App\Enums\Referral\ReferralStatus;
use App\Models\Referral;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Support\Facades\DB;

final class CreateReferral
{
    /** @param array<string, mixed> $attrs */
    public function execute(array $attrs, ?int $userId): Referral
    {
        $referral = DB::transaction(function () use ($attrs, $userId) {
            $prefix = $attrs['arah'] === ReferralDirection::Masuk->value ? 'RJM' : 'RJK';
            $urutan = Sequence::next('referral:'.$prefix.':'.now()->format('Ymd'));

            $referral = Referral::query()->create([
                ...$attrs,
                'nomor' => sprintf('%s-%s-%04d', $prefix, now()->format('Ymd'), $urutan),
                'status' => ReferralStatus::Menunggu,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            // Rujukan balik dibuat -> rujukan asal yang sudah diterima dianggap selesai.
            if ($referral->rujukan_asal_id) {
                Referral::query()->whereKey($referral->rujukan_asal_id)
                    ->where('status', ReferralStatus::Diterima->value)
                    ->update(['status' => ReferralStatus::Selesai->value, 'updated_by' => $userId, 'updated_at' => now()]);
            }

            return $referral;
        });

        AuditLogService::record($userId, 'referral.create', 'Rujukan '.$referral->arah->value.' dicatat', null, [
            'referral_id' => $referral->id, 'patient_id' => $referral->patient_id,
        ]);

        return $referral;
    }
}
