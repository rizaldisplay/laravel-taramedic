<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ServiceLocation;
use App\Models\User;

/**
 * Master Lokasi Pelayanan: daftar/opsi dipakai banyak modul (kunjungan, jadwal, SDMK, panggilan poli),
 * jadi semua akun aktif boleh membaca. Membuat, mengubah, mengimpor = Superadmin/Admin Sistem.
 */
class LokasiPelayananPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive();
    }

    public function view(User $user, ServiceLocation $lokasi): bool
    {
        return $user->isActive();
    }

    public function create(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola());
    }

    public function update(User $user, ServiceLocation $lokasi): bool
    {
        return $this->create($user);
    }
}
