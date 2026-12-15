<?php

namespace App\Actions\Approval;

use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\LogAksi;
use App\Enums\Approval\StepStatus;
use App\Events\ApprovalRequestCancelled;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/** Pengaju menarik pengajuan yang belum selesai. */
final class CancelApprovalRequest
{
    public function handle(ApprovalRequest $request, User $user, ?string $catatan): ApprovalRequest
    {
        $request = DB::transaction(function () use ($request, $user, $catatan) {
            /** @var ApprovalRequest $request */
            $request = ApprovalRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($request->pengaju_id !== $user->id) {
                throw ApprovalException::notOwner();
            }
            if ($request->status->isFinal()) {
                throw ApprovalException::cannotCancel($request->status->label());
            }

            $request->steps()->where('status', StepStatus::Aktif->value)->update(['status' => StepStatus::Menunggu->value]);
            $request->update(['status' => ApprovalStatus::Dibatalkan, 'tahap_aktif' => null, 'decided_at' => now()]);
            $request->logs()->create(['aksi' => LogAksi::Dibatalkan, 'user_id' => $user->id, 'catatan' => $catatan]);
            AuditLogService::record($user->id, 'approval.cancelled', 'Menarik pengajuan di Pusat Persetujuan', null, [
                'approval_request_id' => $request->id,
            ]);

            return $request;
        });

        ApprovalRequestCancelled::dispatch($request);

        return $request;
    }
}
