<?php

namespace App\Models;

use App\Enums\Radiologi\JenisReferensi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Referensi radiologi (kategori, modalitas, proyeksi, lokasi anatomi, bahan kontras, alat).
 * kode_standar: DICOM (modalitas), SNOMED CT (lokasi anatomi), KFA (bahan kontras).
 * meta: bahan_kontras {rute}; alat {merkTipe, nomorSeri, aeTitle}.
 */
class RadiologyReference extends Model
{
    protected $fillable = [
        'jenis', 'kode', 'nama', 'keterangan', 'kode_standar', 'display_standar',
        'parent_id', 'meta', 'is_active', 'urutan', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'jenis' => JenisReferensi::class,
        'meta' => 'array',
        'is_active' => 'boolean',
        'urutan' => 'integer',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @param Builder<self> $q */
    public function scopeOfJenis(Builder $q, JenisReferensi $jenis): void
    {
        $q->where('jenis', $jenis->value);
    }
}
