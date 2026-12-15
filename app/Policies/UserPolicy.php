<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;

/**
 * Pengguna & Hak Akses: hanya Superadmin aktif yang melihat daftar akun, menetapkan peran/penempatan,
 * dan mengubah status akun. Aturan "bukan akun sendiri" dan "minimal satu admin aktif" ada di
 * PenggunaService karena perlu pesan validasi yang jelas.
 */
class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isActive() && $user->role->canManageUsers();
    }

    public function create(User $user): bool
    {
        return $user->isActive() && $user->role->canManageUsers();
    }

    public function update(User $user, User $model): bool
    {
        return $user->isActive() && $user->role->canManageUsers();
    }

    public function delete(User $user, User $model): bool
    {
        if (! $user->role->canManageUsers()) {
            return false;
        }

        if ($user->id === $model->id) {
            return false;
        }

        if ($model->role === UserRole::Admin) {
            return User::query()
                ->where('role', UserRole::Admin)
                ->whereKeyNot($model->id)
                ->exists();
        }

        return true;
    }
}
