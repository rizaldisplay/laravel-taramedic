<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Produsen produk farmasi (Medication.manufacturer). Tidak dihapus, hanya dinonaktifkan. */
class PharmacyManufacturer extends Model
{
    protected $fillable = [
        'kode', 'nama', 'negara_asal', 'telepon', 'email', 'alamat', 'pemasok_kode', 'pemasok_nama',
        'keterangan', 'is_active', 'created_by', 'updated_by',
    ];

    protected $casts = ['is_active' => 'boolean'];

    public function products(): HasMany
    {
        return $this->hasMany(DrugProduct::class, 'manufacturer_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
