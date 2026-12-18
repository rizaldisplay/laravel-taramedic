<?php

namespace App\Models;

use App\Enums\Persediaan\StatusAlat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Unit alat medis reusable (Persediaan > Alat Reusable). Lokasi & status hanya diubah lewat event. */
class MedicalAsset extends Model
{
    protected $fillable = ['kode', 'nama', 'nomor_seri', 'merk_model', 'lokasi', 'kalibrasi_berikutnya', 'status', 'catatan', 'created_by', 'updated_by'];

    protected $casts = [
        'status' => StatusAlat::class,
        'kalibrasi_berikutnya' => 'date',
    ];

    public function events(): HasMany
    {
        return $this->hasMany(MedicalAssetEvent::class)->orderByDesc('id');
    }

    /** Kode, nama, nomor seri, merk/model, atau lokasi (tidak peka huruf). */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(fn (Builder $q) => $q->whereRaw('LOWER(kode) LIKE ?', [$like])
            ->orWhereRaw('LOWER(nama) LIKE ?', [$like])
            ->orWhereRaw('LOWER(nomor_seri) LIKE ?', [$like])
            ->orWhereRaw('LOWER(merk_model) LIKE ?', [$like])
            ->orWhereRaw('LOWER(lokasi) LIKE ?', [$like]));
    }
}
