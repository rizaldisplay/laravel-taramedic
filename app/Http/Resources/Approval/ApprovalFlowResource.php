<?php

namespace App\Http\Resources\Approval;

use App\Enums\Approval\JenisDokumen;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowVersion;
use App\Support\ApprovalTargetLabels;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Alur persetujuan untuk halaman Alur Persetujuan. Butuh relasi `versions.publisher`
 * dan `updater`. Label target dihitung ulang dari data pengguna saat ini.
 *
 * @mixin ApprovalFlow
 */
class ApprovalFlowResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $labels = ApprovalTargetLabels::for(collect($this->tahapan)->flatMap(fn ($t) => $t['targets']));

        return [
            'id' => $this->id,
            'nama' => $this->nama,
            'aktif' => $this->aktif,
            'versiTerbit' => $this->versi_terbit,
            'adaDraf' => $this->ada_draf,
            'statusLabel' => match (true) {
                $this->versi_terbit === null => 'Draf',
                $this->ada_draf => "Terbit v{$this->versi_terbit} · ada perubahan draf",
                default => "Terbit v{$this->versi_terbit}",
            },
            'jenisDokumen' => array_values(array_filter(array_map(
                fn (string $j) => JenisDokumen::tryFrom($j)?->toOption(), $this->jenis_dokumen))),
            'tahapan' => array_map(fn (array $t) => [
                'nama' => $t['nama'],
                'targets' => array_map(fn (array $x) => $labels->describe($x), $t['targets']),
            ], $this->tahapan),
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'diperbaruiOleh' => $this->updater?->name,
            'riwayatVersi' => $this->versions->map(fn (ApprovalFlowVersion $v) => [
                'versi' => $v->versi,
                'jumlahTahap' => count($v->tahapan),
                'jenisDokumen' => array_map(fn (string $j) => JenisDokumen::tryFrom($j)?->label() ?? $j, $v->jenis_dokumen),
                'diterbitkanPada' => $v->published_at?->toIso8601String(),
                'diterbitkanOleh' => $v->publisher?->name,
            ])->values(),
        ];
    }
}
