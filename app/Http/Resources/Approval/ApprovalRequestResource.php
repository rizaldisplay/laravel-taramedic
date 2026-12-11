<?php

namespace App\Http\Resources\Approval;

use App\Models\ApprovalRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Baris daftar Kotak Persetujuan. Butuh relasi `pengaju` dan `steps`.
 *
 * @mixin ApprovalRequest
 */
class ApprovalRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $aktif = $this->tahap_aktif ? $this->steps->firstWhere('urutan', $this->tahap_aktif) : null;

        return [
            'id' => $this->id,
            'nomor' => $this->nomor,
            'nomorDokumen' => $this->nomor_dokumen,
            'judul' => $this->judul,
            'jenisDokumen' => $this->jenis_dokumen->toOption(),
            'pengaju' => $this->pengaju ? ['id' => $this->pengaju->id, 'nama' => $this->pengaju->name] : null,
            'unitPengaju' => $this->unit_pengaju,
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'tahapAktif' => $this->tahap_aktif,
            'namaTahapAktif' => $aktif?->nama_tahap,
            'jumlahTahap' => $this->steps->count(),
            'diajukanPada' => $this->submitted_at?->toIso8601String(),
            'diputuskanPada' => $this->decided_at?->toIso8601String(),
        ];
    }
}
