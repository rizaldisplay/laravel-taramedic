<?php

namespace App\Models;

use App\Enums\Pengadaan\JenisPemasok;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Master pemasok (vendor). Tidak pernah dihapus; arsip = is_active false. */
class Supplier extends Model
{
    protected $fillable = ['kode', 'nama', 'jenis', 'telepon', 'email', 'alamat', 'tempo_hari', 'is_active', 'created_by', 'updated_by'];

    protected $casts = [
        'jenis' => JenisPemasok::class,
        'tempo_hari' => 'integer',
        'is_active' => 'boolean',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(SupplierProduct::class);
    }

    /** Nama, kode, telepon, email (tidak peka huruf besar/kecil). */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';

        return $query->where(function (Builder $q) use ($like) {
            foreach (['nama', 'kode', 'telepon', 'email'] as $kolom) {
                $q->orWhereRaw("LOWER({$kolom}) LIKE ?", [$like]);
            }
        });
    }
}
