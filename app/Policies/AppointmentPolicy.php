<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\User;

/**
 * Jadwal kunjungan memuat identitas pasien (PHI).
 * - lihat : admin, dokter, perawat
 * - buat/batalkan : admin, perawat (petugas pendaftaran)
 */
class AppointmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(...UserRole::klinis(), ...[UserRole::Pendaftaran]);
    }

    public function create(User $user): bool
    {
        return $user->hasRole(...UserRole::pendaftar());
    }

    public function cancel(User $user, Appointment $appointment): bool
    {
        return $this->create($user);
    }
}
