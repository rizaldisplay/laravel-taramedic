<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\HealthWorker;
use App\Models\User;

/**
 * SDMK: daftar (tanpa NIK, NIK tersamar) dipakai banyak modul, jadi semua akun aktif boleh membaca.
 * Detail lengkap (NIK, alamat, kontak, dokumen) serta membuat/mengubah = Superadmin/Admin Sistem.
 * Hapus permanen = hanya Superadmin.
 */
class HealthWorkerPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive();
    }

    public function view(User $user, HealthWorker $worker): bool
    {
        return $this->kelola($user);
    }

    public function create(User $user): bool
    {
        return $this->kelola($user);
    }

    public function update(User $user, HealthWorker $worker): bool
    {
        return $this->kelola($user);
    }

    /** Ekspor roster (berisi NIK) & penandaan data uji. */
    public function manage(User $user): bool
    {
        return $this->kelola($user);
    }

    public function forceDelete(User $user): bool
    {
        return $user->isActive() && $user->hasRole(UserRole::Admin);
    }

    private function kelola(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola());
    }
}
