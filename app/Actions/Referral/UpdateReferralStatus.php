<?php

namespace App\Actions\Referral;

use App\Enums\Referral\ReferralStatus;
use App\Models\Referral;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateReferralStatus
{
    public function execute(Referral $referral, ReferralStatus $to, ?string $alasan, ?int $userId): Referral
    {
        DB::transaction(function () use ($referral, $to, $alasan, $userId) {
            $locked = Referral::query()->lockForUpdate()->findOrFail($referral->id);

            if (! in_array($to, $locked->status->next($locked->arah), true)) {
                throw ValidationException::withMessages([
                    'status' => "Status {$locked->status->label()} tidak dapat diubah menjadi {$to->label()}.",
                ]);
            }
            if (in_array($to, [ReferralStatus::Ditolak, ReferralStatus::Dibatalkan], true) && ! $alasan) {
                throw ValidationException::withMessages(['alasan' => 'Alasan wajib diisi.']);
            }

            $locked->update([
                'status' => $to,
                'alasan_status' => $alasan ?? $locked->alasan_status,
                'updated_by' => $userId,
            ]);
        });

        AuditLogService::record($userId, 'referral.status', 'Status rujukan diubah', null, [
            'referral_id' => $referral->id, 'status' => $to->value,
        ]);

        return $referral->refresh();
    }
}
