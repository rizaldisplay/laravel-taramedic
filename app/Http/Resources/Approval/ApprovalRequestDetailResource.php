<?php

namespace App\Http\Resources\Approval;

use App\Enums\Approval\ApprovalStatus;
use App\Enums\Approval\Keputusan;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestLog;
use App\Models\ApprovalRequestStep;
use App\Support\ApprovalTargetLabels;
use Illuminate\Http\Request;

/**
 * Detail pengajuan: ringkasan, rantai persetujuan, linimasa, dan aksi yang
 * boleh dilakukan pengguna saat ini (backend tetap memeriksa ulang).
 *
 * @mixin ApprovalRequest
 */
class ApprovalRequestDetailResource extends ApprovalRequestResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();
        $labels = ApprovalTargetLabels::for($this->targets->map(fn ($t) => ['type' => $t->target_type->value, 'value' => $t->target_value]));
        $targets = $this->targets->groupBy('urutan');
        $isPengaju = $user && $this->pengaju_id === $user->id;
        $bisaMemutuskan = $user && ! $isPengaju && $this->isActiveApprover($user);

        return [
            ...parent::toArray($request),
            'ringkasan' => $this->ringkasan,
            'tautan' => $this->tautan,
            'versiAlur' => $this->flow_versi,
            'namaAlur' => $this->flow?->nama,
            'rantai' => $this->steps->map(fn (ApprovalRequestStep $s) => [
                'urutan' => $s->urutan,
                'namaTahap' => $s->nama_tahap,
                'status' => $s->status->value,
                'statusLabel' => $s->status->label(),
                'penyetuju' => ($targets[$s->urutan] ?? collect())
                    ->map(fn ($t) => $labels->describe(['type' => $t->target_type->value, 'value' => $t->target_value]))->values(),
                'diputuskanOleh' => $s->decider?->name,
                'diputuskanPada' => $s->decided_at?->toIso8601String(),
                'catatan' => $s->catatan,
            ])->values(),
            'riwayat' => $this->logs->map(fn (ApprovalRequestLog $l) => [
                'aksi' => $l->aksi->value,
                'label' => $l->aksi->label(),
                'tahap' => $l->nama_tahap,
                'oleh' => $l->user?->name,
                'catatan' => $l->catatan,
                'waktu' => $l->created_at?->toIso8601String(),
            ])->values(),
            'izin' => [
                'keputusan' => $bisaMemutuskan
                    ? array_map(fn (Keputusan $k) => ['value' => $k->value, 'label' => $k->label(), 'wajibCatatan' => $k->wajibCatatan()], $this->jenis_dokumen->keputusan())
                    : [],
                'bisaTarik' => $isPengaju && ! $this->status->isFinal(),
                'bisaAjukanUlang' => $isPengaju && $this->status === ApprovalStatus::Dikembalikan,
                'pengajuSendiri' => $isPengaju,
            ],
        ];
    }
}
