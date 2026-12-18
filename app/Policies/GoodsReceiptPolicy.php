<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\GoodsReceipt;
use App\Models\User;

/**
 * Penerimaan Barang (/api/penerimaan-barang/*).
 * Lihat, buat, dan posting: Superadmin/Admin Sistem, Pengelola Pembelian dan Pengadaan, Farmasi
 * (barang biasanya diterima petugas depo farmasi).
 * Ubah/batalkan draf: pembuat draf atau pengelola (Superadmin/Admin Sistem).
 */
class GoodsReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan, UserRole::Farmasi]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, GoodsReceipt $gr): bool
    {
        return $this->create($user) && ($gr->created_by === $user->id || $user->hasRole(...UserRole::pengelola()));
    }

    public function post(User $user, GoodsReceipt $gr): bool
    {
        return $this->create($user);
    }
}
