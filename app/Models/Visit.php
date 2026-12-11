<?php

namespace App\Models;

use App\Enums\Patient\CaraMasuk;
use App\Enums\Patient\JenisLayanan;
use App\Enums\Patient\JenisPembayaran;
use App\Enums\Patient\Penjamin;
use App\Enums\Patient\Prioritas;
use App\Enums\Visit\VisitStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Visit extends Model
{
    protected $fillable = [
        'nomor_kunjungan', 'patient_id', 'poli_id', 'doctor_id', 'service_location_id',
        'jenis_layanan', 'cara_masuk', 'penjamin', 'jenis_pembayaran', 'prioritas',
        'counter_number', 'ticket_id', 'status', 'registered_by', 'registered_at', 'visit_date',
        'call_count', 'called_at', 'served_at', 'finished_at', 'cancelled_at',
        'alasan_batal', 'handled_by',
    ];

    protected $casts = [
        'jenis_layanan' => JenisLayanan::class,
        'cara_masuk' => CaraMasuk::class,
        'penjamin' => Penjamin::class,
        'jenis_pembayaran' => JenisPembayaran::class,
        'prioritas' => Prioritas::class,
        'registered_at' => 'datetime',
        'visit_date' => 'date',
        'called_at' => 'datetime',
        'served_at' => 'datetime',
        'finished_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'call_count' => 'integer',
    ];

    /** Status poli sebagai enum (kolom tetap string agar kode lama tidak berubah). */
    public function statusPoli(): VisitStatus
    {
        return VisitStatus::of($this->status);
    }

    /**
     * Tiket antrean loket asal (A/B/C dari kiosk). Kolom `ticket_id` bertipe
     * string, jadi jangan dipakai untuk whereHas/join (PostgreSQL menolak
     * bigint = varchar); cukup eager load.
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(QueueTicket::class, 'ticket_id');
    }

    /**
     * Nomor yang dipanggil di poli = nomor tiket antrean loket yang sama sejak
     * kiosk sampai selesai (tidak dibuat nomor baru). Kunjungan tanpa tiket
     * (didaftarkan langsung) memakai nomor kunjungan.
     */
    public function nomorAntrean(): string
    {
        $ticket = ctype_digit((string) $this->ticket_id) ? $this->ticket : null;

        return $ticket?->ticket_number ?? (string) $this->nomor_kunjungan;
    }

    public function calls(): HasMany
    {
        return $this->hasMany(VisitCall::class);
    }

    public function appointment(): HasOne
    {
        return $this->hasOne(Appointment::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function poli(): BelongsTo
    {
        return $this->belongsTo(Poli::class);
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(Doctor::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(ServiceLocation::class, 'service_location_id');
    }

    public function registrar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }
}
