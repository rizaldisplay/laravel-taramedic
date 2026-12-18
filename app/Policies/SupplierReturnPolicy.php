<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\SupplierReturn;
use App\Models\User;

/**
 * Retur Pemasok (/api/retur-pemasok/*).
 * Lihat & buat: Superadmin/Admin Sistem, Pengelola Pembelian dan Pengadaan, Farmasi.
 * Ubah/hapus/ajukan/tarik draft: hanya pembuat (pengaju di Pusat Persetujuan harus orang yang sama).
 * Keputusan setuju/tolak diambil di Kotak Persetujuan, bukan di modul ini.
 */
class SupplierReturnPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan, UserRole::Farmasi]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, SupplierReturn $retur): bool
    {
        return $this->create($user) && (int) $retur->created_by === (int) $user->id;
    }
}
