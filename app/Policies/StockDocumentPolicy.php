<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\StockDocument;
use App\Models\User;

/**
 * Persediaan > Transaksi Stok (/api/transaksi-stok).
 * Lihat & buat: Superadmin/Admin Sistem, Farmasi, Pengadaan. Ubah/hapus/posting/ajukan/tarik: pembuat atau pengelola.
 * Keputusan opname/koreksi/pemusnahan diambil di Pusat Persetujuan (penyetuju sesuai alur).
 */
class StockDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->hasRole(...UserRole::pengelola(), ...[UserRole::Farmasi, UserRole::Pengadaan]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function manage(User $user, StockDocument $dokumen): bool
    {
        return $this->viewAny($user) && ($dokumen->created_by === $user->id || $user->hasRole(...UserRole::pengelola()));
    }
}
