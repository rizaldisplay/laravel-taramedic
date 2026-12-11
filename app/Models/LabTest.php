<?php

namespace App\Models;

use App\Enums\Laboratorium\JenisHasilLab;
use App\Enums\Laboratorium\StatusPemetaanLoinc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Item pemeriksaan laboratorium (satu parameter atau panel). */
class LabTest extends Model
{
    protected $fillable = [
        'kode', 'nama', 'deskripsi', 'lab_category_id', 'lab_specimen_id', 'jenis_hasil', 'metode',
        'waktu_menit', 'tampil_permintaan', 'satuan', 'loinc_code', 'loinc_display', 'loinc_status',
        'is_active', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'jenis_hasil' => JenisHasilLab::class,
        'loinc_status' => StatusPemetaanLoinc::class,
        'loinc_divalidasi_at' => 'datetime',
        'tampil_permintaan' => 'boolean',
        'is_active' => 'boolean',
        'waktu_menit' => 'integer',
    ];

    public function kategori(): BelongsTo
    {
        return $this->belongsTo(LabCategory::class, 'lab_category_id');
    }

    public function spesimen(): BelongsTo
    {
        return $this->belongsTo(LabSpecimen::class, 'lab_specimen_id');
    }

    public function rujukan(): HasMany
    {
        return $this->hasMany(LabReferenceRange::class)->orderBy('urutan')->orderBy('id');
    }

    public function paket(): BelongsToMany
    {
        return $this->belongsToMany(LabPackage::class, 'lab_package_items');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
