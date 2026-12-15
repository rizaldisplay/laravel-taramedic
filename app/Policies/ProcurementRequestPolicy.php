<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\ProcurementRequest;
use App\Models\User;

/**
 * Permintaan Pengadaan (/api/permintaan-pengadaan/*).
 * Lihat & buat: Superadmin/Admin Sistem, Pengelola Pembelian dan Pengadaan, Farmasi.
 * Ubah/hapus/ajukan/tarik: hanya pembuat permintaan (pengaju di Pusat Persetujuan harus orang yang sama).
 * Keputusan setuju/tolak/kembalikan diambil di Pusat Persetujuan, bukan di sini.
 */
class ProcurementRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan, UserRole::Farmasi]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, ProcurementRequest $permintaan): bool
    {
        return $this->viewAny($user) && $permintaan->created_by === $user->id;
    }
}
