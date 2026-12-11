<?php

namespace App\Actions\Approval;

use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\JenisDokumen;
use App\Enums\Approval\StepStatus;
use App\Exceptions\ApprovalException;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowVersion;
use App\Models\ApprovalRequest;

/**
 * Mencari versi alur yang berlaku untuk satu jenis dokumen dan menyalin
 * rantainya ke pengajuan (tahap + penyetuju).
 */
final class ApprovalRouting
{
    public function versionFor(JenisDokumen $jenis): ApprovalFlowVersion
    {
        $version = ApprovalFlow::query()->where('aktif', true)->with('publishedVersion')->get()
            ->map(fn (ApprovalFlow $f) => $f->publishedVersion)
            ->filter(fn (?ApprovalFlowVersion $v) => $v && in_array($jenis->value, $v->jenis_dokumen, true))
            ->first();

        return $version ?? throw ApprovalException::noActiveFlow($jenis->label());
    }

    /** Ganti rantai pengajuan dengan tahapan versi ini; tahap 1 langsung aktif. */
    public function apply(ApprovalRequest $request, ApprovalFlowVersion $version): void
    {
        $request->steps()->delete();
        $request->targets()->delete();

        foreach (array_values($version->tahapan) as $i => $tahap) {
            $urutan = $i + 1;
            $request->steps()->create([
                'urutan' => $urutan,
                'nama_tahap' => $tahap['nama'],
                'status' => ($urutan === 1 ? StepStatus::Aktif : StepStatus::Menunggu)->value,
            ]);
            foreach ($tahap['targets'] as $target) {
                $request->targets()->create([
                    'urutan' => $urutan,
                    'target_type' => $target['type'],
                    'target_value' => (string) $target['value'],
                ]);
            }
        }

        $request->forceFill([
            'approval_flow_id' => $version->approval_flow_id,
            'flow_versi' => $version->versi,
            'status' => ApprovalStatus::Menunggu,
            'tahap_aktif' => 1,
            'decided_at' => null,
        ])->save();
    }
}
