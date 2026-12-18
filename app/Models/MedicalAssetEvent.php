<?php

namespace App\Models;

use App\Enums\Persediaan\JenisEventAlat;
use App\Enums\Persediaan\StatusAlat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MedicalAssetEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['medical_asset_id', 'jenis', 'keterangan', 'lokasi_sebelum', 'lokasi', 'status_sebelum', 'status', 'kalibrasi_berikutnya', 'user_id'];

    protected $casts = [
        'jenis' => JenisEventAlat::class,
        'status' => StatusAlat::class,
        'status_sebelum' => StatusAlat::class,
        'kalibrasi_berikutnya' => 'date',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
