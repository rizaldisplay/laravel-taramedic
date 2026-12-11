<?php

namespace App\Actions\Approval;

use App\Exceptions\ApprovalException;
use App\Models\ApprovalFlow;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/**
 * Aktifkan/nonaktifkan alur. Menonaktifkan tidak memengaruhi pengajuan yang
 * sedang berjalan (rantainya sudah tersalin); hanya pengajuan baru yang terdampak.
 */
final class ToggleApprovalFlow
{
    public function __construct(private EnsureNoFlowConflict $conflicts) {}

    public function handle(ApprovalFlow $flow, bool $aktif, User $user): ApprovalFlow
    {
        return DB::transaction(function () use ($flow, $aktif, $user) {
            $flow = ApprovalFlow::query()->lockForUpdate()->with('publishedVersion')->findOrFail($flow->id);

            if ($aktif) {
                if ($flow->publishedVersion === null) {
                    throw ApprovalException::neverPublished();
                }
                $this->conflicts->check($flow, $flow->publishedVersion->jenis_dokumen);
            }

            $flow->update(['aktif' => $aktif, 'updated_by' => $user->id]);
            AuditLogService::record($user->id, 'approval_flow.toggled', $aktif ? 'Mengaktifkan alur persetujuan' : 'Menonaktifkan alur persetujuan', null, [
                'approval_flow_id' => $flow->id,
                'aktif' => $aktif,
            ]);

            return $flow;
        });
    }
}
