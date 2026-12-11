<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabCategory extends Model
{
    protected $fillable = ['kode', 'nama', 'deskripsi', 'urutan', 'is_active', 'created_by', 'updated_by'];

    protected $casts = ['is_active' => 'boolean', 'urutan' => 'integer'];

    public function pemeriksaan(): HasMany
    {
        return $this->hasMany(LabTest::class);
    }
}
