<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\Visit;

/**
 * - Pendaftaran kunjungan: petugas pendaftaran (admin & perawat), sama dengan
 *   hak tambah pasien di PatientPolicy.
 * - Pelayanan poli rawat jalan (worklist, panggil, ubah status): tenaga klinis
 *   (admin, dokter, perawat). Farmasi tidak.
 */
class VisitPolicy
{
    public function create(User $user): bool
    {
        return $user->hasRole(...UserRole::pendaftar());
    }

    public function viewAny(User $user): bool
    {
        return $user->hasRole(...UserRole::klinis(), ...[UserRole::Pendaftaran, UserRole::Kasir]);
    }

    public function serve(User $user, ?Visit $visit = null): bool
    {
        return $user->hasRole(...UserRole::klinis());
    }
}
