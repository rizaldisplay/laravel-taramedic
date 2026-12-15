<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\PurchaseOrder;
use App\Models\User;

/**
 * Pesanan Pembelian (/api/pesanan-pembelian/*).
 * Lihat: Superadmin/Admin Sistem, Pengelola Pembelian dan Pengadaan, Farmasi.
 * Buat & tutup PO: Superadmin/Admin Sistem, Pengelola Pembelian dan Pengadaan.
 * Ubah/hapus/ajukan/tarik draf: hanya pembuat PO (pengaju di Pusat Persetujuan harus orang yang sama).
 */
class PurchaseOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan, UserRole::Farmasi]);
    }

    public function create(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan]);
    }

    public function manage(User $user, PurchaseOrder $po): bool
    {
        return $this->create($user) && $po->created_by === $user->id;
    }

    public function close(User $user, PurchaseOrder $po): bool
    {
        return $this->create($user);
    }
}
