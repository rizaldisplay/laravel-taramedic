<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\SupplierInvoice;
use App\Models\User;

/**
 * Faktur Pemasok (/api/faktur-pemasok/*).
 * Lihat, catat, dan posting: Superadmin/Admin Sistem dan Pengelola Pembelian dan Pengadaan (pembayaran: SupplierPaymentPolicy).
 * Ubah/hapus draf dan batalkan faktur diposting: pembuat faktur atau pengelola (Superadmin/Admin Sistem).
 */
class SupplierInvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Pengadaan]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, SupplierInvoice $faktur): bool
    {
        return $this->create($user) && ($faktur->created_by === $user->id || $user->hasRole(...UserRole::pengelola()));
    }

    public function post(User $user, SupplierInvoice $faktur): bool
    {
        return $this->create($user);
    }
}
