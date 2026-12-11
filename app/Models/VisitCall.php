<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu panggilan pasien ke ruang poli (untuk pengumuman layar TV & riwayat).
 */
class VisitCall extends Model
{
    /**
     * `call_id` pengumuman = id + offset, agar tidak pernah sama dengan id
     * `queue_calls` (frontend membuang call_id yang sudah pernah diputar).
     */
    public const CALL_ID_OFFSET = 1_000_000_000;

    protected $fillable = ['visit_id', 'poli_id', 'service_location_id', 'user_id', 'called_at'];

    protected $casts = ['called_at' => 'datetime'];

    public function announcementCallId(): int
    {
        return self::CALL_ID_OFFSET + $this->id;
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function poli(): BelongsTo
    {
        return $this->belongsTo(Poli::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(ServiceLocation::class, 'service_location_id');
    }
}
