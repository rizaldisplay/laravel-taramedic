<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class LabPackage extends Model
{
    protected $fillable = ['kode', 'nama', 'deskripsi', 'estimasi_menit', 'is_active', 'created_by', 'updated_by'];

    protected $casts = ['is_active' => 'boolean', 'estimasi_menit' => 'integer'];

    public function pemeriksaan(): BelongsToMany
    {
        return $this->belongsToMany(LabTest::class, 'lab_package_items')->withPivot('urutan')->orderByPivot('urutan');
    }
}
