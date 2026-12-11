<?php

namespace App\Actions\Approval;

use App\Models\ApprovalFlow;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;

/**
 * Simpan alur (draf) atau terbitkan sebagai versi baru. Pengajuan baru selalu
 * memakai versi terbit terakhir; draf tidak memengaruhi pengajuan apa pun.
 *
 * @param  array{nama: string, jenisDokumen: list<string>, tahapan: list<array{nama: string, targets: list<array{type: string, value: string}>}>}  $data
 */
final class SaveApprovalFlow
{
    public function __construct(private EnsureNoFlowConflict $conflicts) {}

    public function handle(?ApprovalFlow $flow, array $data, User $user, bool $terbitkan, bool $aktif): ApprovalFlow
    {
        return DB::transaction(function () use ($flow, $data, $user, $terbitkan, $aktif) {
            $flow = $flow
                ? ApprovalFlow::query()->lockForUpdate()->findOrFail($flow->id)
                : new ApprovalFlow(['aktif' => false, 'created_by' => $user->id]);

            $flow->fill([
                'nama' => $data['nama'],
                'jenis_dokumen' => array_values(array_unique($data['jenisDokumen'])),
                'tahapan' => $data['tahapan'],
                'updated_by' => $user->id,
                'ada_draf' => true,
            ])->save();

            if ($terbitkan) {
                if ($aktif) {
                    $this->conflicts->check($flow, $flow->jenis_dokumen);
                }
                $versi = ($flow->versi_terbit ?? 0) + 1;
                $flow->versions()->create([
                    'versi' => $versi,
                    'nama' => $flow->nama,
                    'jenis_dokumen' => $flow->jenis_dokumen,
                    'tahapan' => $flow->tahapan,
                    'published_by' => $user->id,
                    'published_at' => now(),
                ]);
                $flow->update(['versi_terbit' => $versi, 'ada_draf' => false, 'aktif' => $aktif]);
            }

            AuditLogService::record($user->id, $terbitkan ? 'approval_flow.published' : 'approval_flow.saved',
                $terbitkan ? 'Menerbitkan alur persetujuan' : 'Menyimpan draf alur persetujuan', null, [
                    'approval_flow_id' => $flow->id,
                    'versi' => $flow->versi_terbit,
                    'aktif' => $flow->aktif,
                ]);

            return $flow;
        });
    }
}
