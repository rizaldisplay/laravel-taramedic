<?php

namespace App\Actions\Approval;

use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\Keputusan;
use App\Enums\Approval\StepStatus;
use App\Events\ApprovalRequestDecided;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/**
 * Keputusan penyetuju tahap aktif. Setuju → tahap berikutnya (atau selesai
 * disetujui pada tahap terakhir); Tolak → selesai ditolak; Kembalikan →
 * pengaju merevisi lalu mengajukan ulang.
 */
final class DecideApprovalRequest
{
    public function handle(ApprovalRequest $request, User $user, Keputusan $keputusan, ?string $catatan): ApprovalRequest
    {
        $request = DB::transaction(function () use ($request, $user, $keputusan, $catatan) {
            /** @var ApprovalRequest $request */
            $request = ApprovalRequest::query()->lockForUpdate()->findOrFail($request->id);

            if ($request->status !== ApprovalStatus::Menunggu) {
                throw ApprovalException::notPending($request->status->label());
            }
            if ($request->pengaju_id === $user->id) {
                throw ApprovalException::selfDecision();
            }
            if (! $request->isActiveApprover($user)) {
                throw ApprovalException::notYourTurn();
            }
            if ($keputusan === Keputusan::Kembalikan && ! $request->jenis_dokumen->bisaDikembalikan()) {
                throw ApprovalException::returnNotAllowed($request->jenis_dokumen->label());
            }

            $now = now();
            $step = $request->steps()->where('urutan', $request->tahap_aktif)->firstOrFail();
            $step->update([
                'status' => $keputusan->stepStatus(),
                'decided_by' => $user->id,
                'decided_at' => $now,
                'catatan' => $catatan,
            ]);

            $next = $keputusan === Keputusan::Setuju
                ? $request->steps()->where('urutan', '>', $step->urutan)->first()
                : null;

            if ($next !== null) {
                $next->update(['status' => StepStatus::Aktif]);
                $request->update(['tahap_aktif' => $next->urutan]);
            } else {
                $request->update([
                    'status' => match ($keputusan) {
                        Keputusan::Setuju => ApprovalStatus::Disetujui,
                        Keputusan::Tolak => ApprovalStatus::Ditolak,
                        Keputusan::Kembalikan => ApprovalStatus::Dikembalikan,
                    },
                    'tahap_aktif' => null,
                    'decided_at' => $keputusan === Keputusan::Kembalikan ? null : $now,
                ]);
            }

            $request->logs()->create([
                'urutan' => $step->urutan,
                'nama_tahap' => $step->nama_tahap,
                'aksi' => $keputusan->logAksi(),
                'user_id' => $user->id,
                'catatan' => $catatan,
            ]);
            AuditLogService::record($user->id, 'approval.decided', 'Memutuskan pengajuan di Pusat Persetujuan', null, [
                'approval_request_id' => $request->id,
                'tahap' => $step->urutan,
                'keputusan' => $keputusan->value,
            ]);

            return $request;
        });

        // Modul sumber hanya perlu tahu hasil akhir atau permintaan revisi.
        if ($request->status !== ApprovalStatus::Menunggu) {
            ApprovalRequestDecided::dispatch($request, $keputusan);
        }

        return $request;
    }
}
