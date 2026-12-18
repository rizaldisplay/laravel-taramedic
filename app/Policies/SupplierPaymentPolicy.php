<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\SupplierPayment;
use App\Models\User;

/**
 * Pembayaran Pemasok (/api/pembayaran-pemasok/*). Keputusan diambil di Pusat Persetujuan, bukan di sini.
 * Lihat & catat: Superadmin/Admin Sistem dan Pengelola Pembelian dan Pengadaan.
 * Ubah/ajukan/tarik/batalkan: pembuat dokumen atau pengelola (Superadmin/Admin Sistem).
 */
class SupplierPaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, SupplierPayment $pembayaran): bool
    {
        return $this->create($user) && ($pembayaran->created_by === $user->id || $user->hasRole(...UserRole::pengelola()));
    }
}
