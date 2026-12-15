<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\Patient;
use App\Models\User;

/**
 * Data pasien = data kesehatan (PHI). Akses sesuai peran klinik:
 * - lihat  : admin, dokter, perawat (pendaftaran & pemeriksaan)
 * - tambah/ubah identitas: admin, perawat (petugas pendaftaran)
 * Farmasi tidak membuka master pasien; data yang dibutuhkan untuk resep
 * disediakan lewat endpoint resep sendiri.
 */
class PatientPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(...UserRole::klinis(), ...[UserRole::Pendaftaran, UserRole::Kasir]);
    }

    public function view(User $user, Patient $patient): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole(...UserRole::pendaftar());
    }

    public function update(User $user, Patient $patient): bool
    {
        return $this->create($user);
    }
}
