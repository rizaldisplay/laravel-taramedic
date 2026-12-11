<?php

namespace App\Models;

use App\Enums\Klinis\KelompokReferensiKlinis;
use Illuminate\Database\Eloquent\Model;

/** Referensi klinis sistem. Dikelola ReferensiKlinisSeeder; UI hanya-baca. */
class ClinicalReference extends Model
{
    protected $fillable = [
        'kelompok', 'kode', 'nama', 'deskripsi', 'satuan', 'satuan_ucum', 'tampilan',
        'kode_standar', 'display_standar', 'is_active', 'urutan',
    ];

    protected $casts = [
        'kelompok' => KelompokReferensiKlinis::class,
        'is_active' => 'boolean',
        'urutan' => 'integer',
    ];
}
