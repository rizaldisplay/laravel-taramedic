<?php

namespace App\Http\Resources\Pengguna;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Akun staf untuk halaman Pengguna & Hak Akses. Tanpa nomor HP, password, atau data 2FA.
 *
 * @mixin User
 */
class PenggunaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nama' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'profesi' => $this->profesi,
            'jabatan' => $this->jabatan,
            'unitKerja' => $this->unitKerja ? ['id' => $this->unitKerja->id, 'nama' => $this->unitKerja->name] : null,
            'role' => $this->role?->value,
            'roleLabel' => $this->role?->label(),
            'status' => $this->isActive() ? 'aktif' : 'nonaktif',
            'nonaktifAt' => $this->nonaktif_at?->toIso8601String(),
            'akunSendiri' => $request->user()?->id === $this->id,
        ];
    }
}
