<?php

namespace App\Models;

use App\Enums\Radiologi\KebutuhanKontras;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Katalog pemeriksaan radiologi. loinc_code = ServiceRequest.code SATUSEHAT;
 * modalitas -> ImagingStudy.modality (DICOM); lokasi anatomi -> bodySite (SNOMED CT).
 */
class RadiologyExam extends Model
{
    protected $fillable = [
        'kode', 'nama', 'deskripsi', 'kategori_id', 'modalitas_id', 'lokasi_anatomi_id', 'proyeksi_ids',
        'kontras', 'bahan_kontras_id', 'butuh_lateralitas', 'loinc_code', 'loinc_display',
        'icd9cm_code', 'persiapan', 'durasi_menit', 'is_active', 'urutan', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'proyeksi_ids' => 'array',
        'kontras' => KebutuhanKontras::class,
        'butuh_lateralitas' => 'boolean',
        'is_active' => 'boolean',
        'urutan' => 'integer',
        'durasi_menit' => 'integer',
    ];

    public function kategori(): BelongsTo
    {
        return $this->belongsTo(RadiologyReference::class, 'kategori_id');
    }

    public function modalitas(): BelongsTo
    {
        return $this->belongsTo(RadiologyReference::class, 'modalitas_id');
    }

    public function lokasiAnatomi(): BelongsTo
    {
        return $this->belongsTo(RadiologyReference::class, 'lokasi_anatomi_id');
    }

    public function bahanKontras(): BelongsTo
    {
        return $this->belongsTo(RadiologyReference::class, 'bahan_kontras_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return Collection<int, RadiologyReference> */
    public function proyeksi(): Collection
    {
        $ids = $this->proyeksi_ids ?? [];

        return $ids === []
            ? new Collection
            : RadiologyReference::query()->whereIn('id', $ids)->orderBy('urutan')->get();
    }
}
