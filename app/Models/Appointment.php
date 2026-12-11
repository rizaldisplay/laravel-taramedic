<?php

namespace App\Models;

use App\Enums\Appointment\AppointmentStatus;
use App\Enums\Appointment\AppointmentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends Model
{
    protected $fillable = [
        'kode', 'patient_id', 'poli_id', 'doctor_id', 'service_location_id',
        'appointment_type', 'status', 'tanggal', 'jam_mulai', 'jam_selesai', 'durasi_menit',
        'catatan', 'alasan_batal', 'slot_key', 'patient_day_key', 'visit_id', 'satusehat_id',
        'created_by', 'cancelled_by', 'cancelled_at',
    ];

    protected $casts = [
        'status' => AppointmentStatus::class,
        'appointment_type' => AppointmentType::class,
        'tanggal' => 'date',
        'cancelled_at' => 'datetime',
    ];

    public static function slotKey(int $doctorId, string $tanggal, string $jamMulai): string
    {
        return $doctorId.'|'.$tanggal.'|'.substr($jamMulai, 0, 5);
    }

    public static function patientDayKey(int $patientId, int $poliId, string $tanggal): string
    {
        return $patientId.'|'.$poliId.'|'.$tanggal;
    }

    public function jamMulai(): string
    {
        return substr((string) $this->jam_mulai, 0, 5);
    }

    public function jamSelesai(): string
    {
        return substr((string) $this->jam_selesai, 0, 5);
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

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
