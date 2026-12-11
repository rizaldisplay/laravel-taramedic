<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LabSpecimen extends Model
{
    protected $fillable = ['kode', 'nama', 'tabung_wadah', 'volume_minimal', 'snomed_code', 'snomed_display', 'is_active', 'created_by', 'updated_by'];

    protected $casts = ['is_active' => 'boolean'];

    public function pemeriksaan(): HasMany
    {
        return $this->hasMany(LabTest::class);
    }
}
