<?php

namespace App\Models;

use App\Enums\Farmasi\JenisReferensiFarmasi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Referensi farmasi. `kode` = kode standar untuk jenis bersistem (KFA zat aktif, medication-form Kemenkes),
 * selain itu kode lokal. `meta` per jenis:
 * - formularium: {approvalRequired, cakupan}
 * - obat_khusus: {kategori, approvalRequired, doubleCheckRequired}
 * - template_racikan: {kategori, bentukSediaan, ringkasanBahan}
 */
class PharmacyReference extends Model
{
    protected $fillable = ['jenis', 'kode', 'nama', 'keterangan', 'meta', 'is_active', 'created_by', 'updated_by'];

    protected $casts = [
        'jenis' => JenisReferensiFarmasi::class,
        'meta' => 'array',
        'is_active' => 'boolean',
    ];

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @param Builder<self> $q */
    public function scopeOfJenis(Builder $q, JenisReferensiFarmasi $jenis): void
    {
        $q->where('jenis', $jenis->value);
    }
}
