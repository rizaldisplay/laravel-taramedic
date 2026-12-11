<?php

namespace App\Models;

use App\Enums\Referral\ReferralDirection;
use App\Enums\Referral\ReferralPriority;
use App\Enums\Referral\ReferralStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Referral extends Model
{
    protected $fillable = [
        'nomor', 'arah', 'patient_id', 'visit_id', 'poli_id', 'doctor_id',
        'faskes_nama', 'faskes_kode', 'faskes_ihs', 'dokter_eksternal', 'layanan_tujuan', 'nomor_surat_asal',
        'tanggal_rujukan', 'tanggal_diterima', 'tanggal_rencana', 'prioritas',
        'diagnosis_kode', 'diagnosis_nama', 'alasan', 'catatan',
        'status', 'alasan_status', 'rujukan_asal_id', 'satusehat_id', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'arah' => ReferralDirection::class,
        'status' => ReferralStatus::class,
        'prioritas' => ReferralPriority::class,
        'tanggal_rujukan' => 'date',
        'tanggal_diterima' => 'date',
        'tanggal_rencana' => 'date',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function poli(): BelongsTo
    {
        return $this->belongsTo(Poli::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function asal(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rujukan_asal_id');
    }

    /** Rujukan balik yang menjawab rujukan ini. */
    public function balasan(): HasMany
    {
        return $this->hasMany(self::class, 'rujukan_asal_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
