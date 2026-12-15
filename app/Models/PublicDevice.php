<?php

namespace App\Models;

use App\Enums\PerangkatPublik\JenisPerangkatPublik;
use App\Enums\PerangkatPublik\StatusPerangkatPublik;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PublicDevice extends Model
{
    protected $fillable = [
        'uuid', 'nama', 'jenis', 'unit', 'status', 'kode_hash', 'kode_kedaluwarsa_at', 'token_hash',
        'terhubung_at', 'terakhir_aktif_at', 'ip_terakhir', 'user_agent', 'dibuat_oleh', 'dicabut_at', 'dicabut_oleh',
    ];

    protected $hidden = ['kode_hash', 'token_hash'];

    protected function casts(): array
    {
        return [
            'jenis' => JenisPerangkatPublik::class,
            'status' => StatusPerangkatPublik::class,
            'kode_kedaluwarsa_at' => 'datetime',
            'terhubung_at' => 'datetime',
            'terakhir_aktif_at' => 'datetime',
            'dicabut_at' => 'datetime',
        ];
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibuat_oleh');
    }
}
