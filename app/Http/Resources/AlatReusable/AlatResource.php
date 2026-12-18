<?php

namespace App\Http\Resources\AlatReusable;

use App\Models\MedicalAsset;
use App\Models\MedicalAssetEvent;
use App\Services\Persediaan\AlatReusableService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MedicalAsset
 * Riwayat (`historiEvent`) hanya disertakan bila relasi events sudah dimuat (detail).
 */
class AlatResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $kal = $this->kalibrasi_berikutnya;
        $hariIni = today();

        return [
            'id' => (string) $this->id,
            'kodeAset' => $this->kode,
            'namaAlat' => $this->nama,
            'nomorSerial' => $this->nomor_seri,
            'merkModel' => $this->merk_model,
            'lokasi' => $this->lokasi,
            'kalibrasiBerikutnya' => $kal?->format('Y-m-d'),
            'kalibrasiLewat' => $kal !== null && $kal->lt($hariIni),
            'kalibrasiSegera' => $kal !== null && $kal->gte($hariIni) && $kal->lte($hariIni->copy()->addDays(AlatReusableService::HARI_KALIBRASI_SEGERA)),
            'status' => $this->status->value,
            'statusLabel' => $this->status->label(),
            'catatan' => $this->catatan,
            'jumlahEvent' => (int) ($this->events_count ?? ($this->relationLoaded('events') ? $this->events->count() : 0)),
            'diperbaruiPada' => $this->updated_at?->toIso8601String(),
            'historiEvent' => $this->whenLoaded('events', fn () => $this->events->map(fn (MedicalAssetEvent $e) => [
                'id' => (string) $e->id,
                'jenis' => $e->jenis->value,
                'jenisLabel' => $e->jenis->label(),
                'keterangan' => $e->keterangan,
                'lokasiSebelum' => $e->lokasi_sebelum,
                'lokasi' => $e->lokasi,
                'statusSebelum' => $e->status_sebelum?->value,
                'status' => $e->status->value,
                'statusLabel' => $e->status->label(),
                'kalibrasiBerikutnya' => $e->kalibrasi_berikutnya?->format('Y-m-d'),
                'petugas' => $e->user?->name ?? 'Sistem',
                'waktu' => $e->created_at?->toIso8601String(),
            ])->values()),
        ];
    }
}
