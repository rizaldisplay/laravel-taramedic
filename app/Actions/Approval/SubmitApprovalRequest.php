<?php

namespace App\Actions\Approval;

use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\LogAksi;
use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Titik masuk modul sumber (PO, retur, koreksi catatan klinis, ...): ajukan
 * dokumen ke alur aktif untuk jenisnya. Hasil akhir diterima modul sumber
 * lewat event `ApprovalRequestDecided`.
 *
 * @param  array{nomorDokumen: string, judul: string, ringkasan?: ?string, unitPengaju?: ?string, tautan?: ?string}  $data
 */
final class SubmitApprovalRequest
{
    public function __construct(private ApprovalRouting $routing) {}

    public function handle(JenisDokumen $jenis, User $pengaju, array $data, ?Model $subject = null): ApprovalRequest
    {
        return DB::transaction(function () use ($jenis, $pengaju, $data, $subject) {
            $version = $this->routing->versionFor($jenis);
            $now = now();

            $request = ApprovalRequest::query()->create([
                'nomor' => sprintf('PST-%s-%04d', $now->format('Ym'), Sequence::next('approval:'.$now->format('Ym'))),
                'jenis_dokumen' => $jenis,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
                'nomor_dokumen' => $data['nomorDokumen'],
                'judul' => $data['judul'],
                'ringkasan' => $data['ringkasan'] ?? null,
                'unit_pengaju' => $data['unitPengaju'] ?? null,
                'tautan' => $data['tautan'] ?? null,
                'status' => ApprovalStatus::Menunggu,
                'flow_versi' => $version->versi,
                'pengaju_id' => $pengaju->id,
                'submitted_at' => $now,
            ]);
            $this->routing->apply($request, $version);

            $request->logs()->create(['aksi' => LogAksi::Diajukan, 'user_id' => $pengaju->id]);
            AuditLogService::record($pengaju->id, 'approval.submitted', 'Mengajukan dokumen ke Pusat Persetujuan', null, [
                'approval_request_id' => $request->id,
                'jenis_dokumen' => $jenis->value,
                'flow_id' => $version->approval_flow_id,
                'flow_versi' => $version->versi,
            ]);

            return $request;
        });
    }
}
