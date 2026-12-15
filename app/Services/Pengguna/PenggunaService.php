<?php

namespace App\Services\Pengguna;

use App\Enums\UserRole;
use App\Models\Poli;
use App\Models\RefreshToken;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pengguna & Hak Akses: daftar akun staf, penetapan peran + penempatan, dan status akun.
 * Akun tidak dihapus dari sini (jejak audit & relasi tetap utuh); cukup dinonaktifkan.
 */
class PenggunaService
{
    /** @param  'aktif'|'nonaktif'|'semua'  $status */
    public function list(string $term, string $status, int $page, int $perPage): LengthAwarePaginator
    {
        return User::query()
            ->with('unitKerja:id,name')
            ->when($status === 'aktif', fn (Builder $q) => $q->where('is_active', true))
            ->when($status === 'nonaktif', fn (Builder $q) => $q->where('is_active', false))
            ->when($term !== '', fn (Builder $q) => $this->search($q, $term))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** Opsi form: peran sistem (enum UserRole) dan unit kerja aktif dari master Unit/Poli. */
    public function opsi(): array
    {
        return [
            'role' => array_map(fn (UserRole $r) => ['value' => $r->value, 'label' => $r->label()], UserRole::cases()),
            'unitKerja' => Poli::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Poli $p) => ['id' => $p->id, 'nama' => $p->name])->all(),
        ];
    }

    /**
     * @param  array{profesi: string, jabatan: ?string, unit_kerja_id: ?int, role: UserRole}  $data
     */
    public function aturAkses(User $target, array $data, User $aktor): User
    {
        return DB::transaction(function () use ($target, $data, $aktor): User {
            $target = User::query()->lockForUpdate()->findOrFail($target->id);

            if ($target->role !== $data['role']) {
                if ($target->id === $aktor->id) {
                    throw ValidationException::withMessages(['role' => 'Anda tidak dapat mengubah peran akun sendiri.']);
                }

                if ($target->role === UserRole::Admin && $target->isActive()) {
                    $this->pastikanAdminLainAktif($target, 'role');
                }
            }

            $unitId = $data['unit_kerja_id'];
            if ($unitId !== null && $unitId !== $target->unit_kerja_id && ! Poli::query()->whereKey($unitId)->where('is_active', true)->exists()) {
                throw ValidationException::withMessages(['unitKerjaId' => 'Unit kerja nonaktif tidak bisa dipilih.']);
            }

            $sebelum = $this->jejak($target);
            $target->fill($data)->save();
            $sesudah = $this->jejak($target);

            $berubah = array_keys(array_diff_assoc(array_map('strval', $sesudah), array_map('strval', $sebelum)));
            if ($berubah !== []) {
                AuditLogService::record(
                    $aktor->id,
                    in_array('role', $berubah, true) ? 'user.role.update' : 'user.placement.update',
                    "Peran/penempatan akun {$target->username} diubah",
                    null,
                    ['user_id' => $target->id, 'sebelum' => array_intersect_key($sebelum, array_flip($berubah)), 'sesudah' => array_intersect_key($sesudah, array_flip($berubah))],
                );
            }

            return $target->load('unitKerja:id,name');
        });
    }

    public function ubahStatus(User $target, bool $aktif, User $aktor): User
    {
        return DB::transaction(function () use ($target, $aktif, $aktor): User {
            $target = User::query()->lockForUpdate()->findOrFail($target->id);

            if ($target->isActive() === $aktif) {
                return $target->load('unitKerja:id,name');
            }

            if (! $aktif) {
                if ($target->id === $aktor->id) {
                    throw ValidationException::withMessages(['aktif' => 'Anda tidak dapat menonaktifkan akun sendiri.']);
                }

                if ($target->role === UserRole::Admin) {
                    $this->pastikanAdminLainAktif($target, 'aktif');
                }
            }

            $target->forceFill([
                'is_active' => $aktif,
                'nonaktif_at' => $aktif ? null : now(),
                'nonaktif_by' => $aktif ? null : $aktor->id,
            ])->save();

            if (! $aktif) {
                // Sesi berikutnya tidak bisa diperpanjang; access token lama ditolak EnsureAccountActive.
                RefreshToken::query()->where('user_id', $target->id)->where('is_revoked', false)->update(['is_revoked' => true]);
            }

            AuditLogService::record(
                $aktor->id,
                $aktif ? 'user.activate' : 'user.deactivate',
                ($aktif ? 'Akun diaktifkan: ' : 'Akun dinonaktifkan: ').$target->username,
                null,
                ['user_id' => $target->id, 'role' => $target->role?->value],
            );

            return $target->load('unitKerja:id,name');
        });
    }

    /** Sistem wajib punya minimal satu Superadmin aktif selain akun yang diubah. */
    private function pastikanAdminLainAktif(User $target, string $field): void
    {
        $adaLain = User::query()
            ->where('role', UserRole::Admin)
            ->where('is_active', true)
            ->whereKeyNot($target->id)
            ->lockForUpdate()
            ->exists();

        if (! $adaLain) {
            throw ValidationException::withMessages([$field => 'Sistem harus memiliki minimal satu Superadmin aktif.']);
        }
    }

    private function search(Builder $q, string $term): void
    {
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
        $peran = array_values(array_map(
            fn (UserRole $r) => $r->value,
            array_filter(UserRole::cases(), fn (UserRole $r) => str_contains(mb_strtolower($r->label()), mb_strtolower($term))),
        ));

        $q->where(function (Builder $w) use ($like, $peran): void {
            foreach (['name', 'username', 'email', 'profesi', 'jabatan'] as $kolom) {
                $w->orWhereRaw("LOWER({$kolom}) LIKE ?", [$like]);
            }
            $w->orWhereHas('unitKerja', fn (Builder $u) => $u->whereRaw('LOWER(name) LIKE ?', [$like]));
            if ($peran !== []) {
                $w->orWhereIn('role', $peran);
            }
        });
    }

    /** @return array<string, mixed> */
    private function jejak(User $u): array
    {
        return [
            'role' => $u->role?->value,
            'profesi' => $u->profesi,
            'jabatan' => $u->jabatan,
            'unit_kerja_id' => $u->unit_kerja_id,
        ];
    }
}
