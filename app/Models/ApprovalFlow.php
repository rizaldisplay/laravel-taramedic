<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Alur persetujuan. `jenis_dokumen` + `tahapan` = salinan kerja (bisa draf);
 * yang dipakai untuk pengajuan baru adalah versi terbit terakhir.
 *
 * Bentuk `tahapan`: [{nama: string, targets: [{type: peran|pengguna, value: string}]}]
 */
class ApprovalFlow extends Model
{
    protected $fillable = ['nama', 'jenis_dokumen', 'tahapan', 'aktif', 'versi_terbit', 'ada_draf', 'created_by', 'updated_by'];

    protected $casts = [
        'jenis_dokumen' => 'array',
        'tahapan' => 'array',
        'aktif' => 'boolean',
        'ada_draf' => 'boolean',
        'versi_terbit' => 'integer',
    ];

    public function versions(): HasMany
    {
        return $this->hasMany(ApprovalFlowVersion::class)->orderByDesc('versi');
    }

    public function publishedVersion(): HasOne
    {
        return $this->hasOne(ApprovalFlowVersion::class)->ofMany('versi', 'max');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
