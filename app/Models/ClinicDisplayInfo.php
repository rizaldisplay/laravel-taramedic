<?php

namespace App\Models;

use App\Enums\InformasiKlinik\KategoriInformasi;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu item informasi layar antrean (teks berjalan / jam operasional / reservasi layanan). */
class ClinicDisplayInfo extends Model
{
    protected $fillable = [
        'kategori', 'judul', 'deskripsi', 'kontak_atau_jam', 'tautan_reservasi', 'urutan', 'is_active', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'kategori' => KategoriInformasi::class,
            'urutan' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function pengubah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @param  Builder<self>  $query */
    public function scopeTerurut(Builder $query): void
    {
        $query->orderBy('kategori')->orderBy('urutan')->orderBy('id');
    }
}
