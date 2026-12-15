<?php

namespace App\Actions\Approval;

use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\LogAksi;
use App\Events\ApprovalRequestResubmitted;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/**
 * Ajukan ulang pengajuan yang dikembalikan. Rantai disalin ulang dari versi
 * alur yang berlaku sekarang dan dimulai lagi dari tahap 1.
 */
final class ResubmitApprovalRequest
{
    public function __construct(private ApprovalRouting $routing) {}

    public function handle(ApprovalRequest $request, User $user, ?string $catatan): ApprovalRequest
    {
        $request = DB::transaction(function () use ($request, $user, $catatan) {
            /** @var ApprovalRequest $request */
            $request = ApprovalRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($request->pengaju_id !== $user->id) {
                throw ApprovalException::notOwner();
            }
            if ($request->status !== ApprovalStatus::Dikembalikan) {
                throw ApprovalException::cannotResubmit($request->status->label());
            }

            $version = $this->routing->versionFor($request->jenis_dokumen);
            $this->routing->apply($request, $version);
            $request->update(['submitted_at' => now()]);

            $request->logs()->create(['aksi' => LogAksi::DiajukanUlang, 'user_id' => $user->id, 'catatan' => $catatan]);
            AuditLogService::record($user->id, 'approval.resubmitted', 'Mengajukan ulang dokumen di Pusat Persetujuan', null, [
                'approval_request_id' => $request->id,
                'flow_versi' => $version->versi,
            ]);

            return $request;
        });

        ApprovalRequestResubmitted::dispatch($request);

        return $request;
    }
}
