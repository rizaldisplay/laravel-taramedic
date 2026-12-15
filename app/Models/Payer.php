<?php

namespace App\Models;

use App\Enums\Tarif\Penjamin as JenisTarif;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Master penjamin (Organisasi > Unit & Poli > Master penjamin). `jenis_tarif` = kolom tarif internal klinik yang dipakai. */
class Payer extends Model
{
    protected $fillable = ['kode', 'nama', 'deskripsi', 'jenis_tarif', 'is_active', 'updated_by'];

    protected function casts(): array
    {
        return ['jenis_tarif' => JenisTarif::class, 'is_active' => 'boolean'];
    }

    public function pengubah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
