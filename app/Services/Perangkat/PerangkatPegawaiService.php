<?php

namespace App\Services\Perangkat;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\RefreshToken;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Perangkat\IdentitasPerangkat;
use App\Support\Perangkat\UserAgent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manajemen perangkat pegawai.
 *
 * Sumber data:
 * - Perangkat   = `trusted_devices` (dicatat saat login), status diblokir = `is_trusted=false`.
 * - Sesi aktif  = `refresh_tokens` yang belum dicabut & belum kedaluwarsa, dikelompokkan per akun + perangkat.
 * - Riwayat     = `audit_logs` aksi `auth.*` (login berhasil/gagal/diblokir).
 * - Audit       = `audit_logs` aksi `device.*` (tindakan admin).
 *
 * device_id asli dan isi refresh token tidak pernah dikirim ke klien; yang tampil hanya sidik pendek.
 */
class PerangkatPegawaiService
{
    public const AKSI_LOGIN = [
        'berhasil' => ['auth.login_success'],
        'gagal' => ['auth.login_failed', 'auth.otp_failed'],
        'diblokir' => ['auth.login_blocked'],
    ];

    public const LABEL_AUDIT = [
        'device.session.end' => 'Sesi diakhiri',
        'device.block' => 'Perangkat diblokir',
        'device.unblock' => 'Blokir dibuka',
        'device.is_revoked' => 'Akses perangkat dicabut',
    ];

    public function ringkasan(): array
    {
        $awalHari = now()->startOfDay();
        $sesi = $this->sesiAktifQuery()->select('user_id', 'device_id')->distinct();

        return [
            'perangkatTerdaftar' => TrustedDevice::query()->count(),
            'perangkatDiblokir' => TrustedDevice::query()->where('is_trusted', false)->count(),
            'sesiAktif' => DB::query()->fromSub($sesi, 's')->count(),
            'pegawaiDaring' => $this->sesiAktifQuery()->distinct()->count('user_id'),
            'loginBerhasilHariIni' => AuditLog::query()->whereIn('action', self::AKSI_LOGIN['berhasil'])->where('created_at', '>=', $awalHari)->count(),
            'loginGagalHariIni' => AuditLog::query()->whereIn('action', [...self::AKSI_LOGIN['gagal'], ...self::AKSI_LOGIN['diblokir']])->where('created_at', '>=', $awalHari)->count(),
        ];
    }

    /** @param  ?string  $status  aktif|tidak_aktif|diblokir */
    public function perangkat(string $term, ?string $status, int $page, int $perPage, ?string $didSaya, int $userSaya): LengthAwarePaginator
    {
        $p = TrustedDevice::query()
            ->with('user:id,name,username,role')
            ->when($status === 'diblokir', fn (Builder $q) => $q->where('is_trusted', false))
            ->when($status === 'aktif', fn (Builder $q) => $q->where('is_trusted', true)->whereExists($this->punyaSesi()))
            ->when($status === 'tidak_aktif', fn (Builder $q) => $q->where('is_trusted', true)->whereNotExists($this->punyaSesi()))
            ->when($term !== '', function (Builder $q) use ($term): void {
                $like = $this->like($term);
                $q->where(function (Builder $w) use ($like): void {
                    $w->whereRaw('LOWER(device_name) LIKE ?', [$like])
                        ->orWhere('ip_address', 'like', $like)
                        ->orWhereHas('user', fn (Builder $u) => $this->cariUser($u, $like));
                });
            })
            ->orderByDesc('last_active_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $devices = collect($p->items());
        $jumlahSesi = $this->sesiAktifQuery()
            ->whereIn('user_id', $devices->pluck('user_id')->unique())
            ->whereIn('device_id', $devices->pluck('device_id')->unique())
            ->selectRaw('user_id, device_id, COUNT(*) as jumlah')
            ->groupBy('user_id', 'device_id')
            ->get()
            ->mapWithKeys(fn ($r) => [$r->user_id.'|'.$r->device_id => (int) $r->jumlah]);

        $p->setCollection($devices->map(function (TrustedDevice $d) use ($jumlahSesi, $didSaya, $userSaya): array {
            $ua = UserAgent::parse($d->user_agent);
            $sesi = $jumlahSesi->get($d->user_id.'|'.$d->device_id, 0);

            return [
                'id' => $d->id,
                'nama' => $d->device_name ?: $ua['nama'],
                'jenis' => $ua['jenis'],
                'os' => $ua['os'],
                'peramban' => $ua['peramban'],
                'sidik' => IdentitasPerangkat::sidik($d->device_id),
                'pengguna' => $this->pengguna($d->user),
                'ip' => $d->ip_address,
                'terakhirAktif' => $d->last_active_at?->toIso8601String(),
                'terdaftar' => $d->created_at?->toIso8601String(),
                'status' => ! $d->is_trusted ? 'diblokir' : ($sesi > 0 ? 'aktif' : 'tidak_aktif'),
                'jumlahSesi' => $sesi,
                'perangkatSaya' => $d->user_id === $userSaya && $d->device_id === $didSaya,
            ];
        }));

        return $p;
    }

    public function sesi(string $term, int $page, int $perPage, ?string $didSaya, int $userSaya): LengthAwarePaginator
    {
        $p = $this->sesiAktifQuery()
            ->selectRaw('user_id, device_id, MAX(id) as id, MIN(created_at) as mulai, MAX(created_at) as diperbarui, MAX(expires_at) as kedaluwarsa, COUNT(*) as jumlah')
            ->when($term !== '', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => $this->cariUser($u, $this->like($term))))
            ->groupBy('user_id', 'device_id')
            ->orderByDesc('diperbarui')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $baris = collect($p->items());
        $terbaru = RefreshToken::query()->whereIn('id', $baris->pluck('id'))->get(['id', 'ip_address', 'user_agent'])->keyBy('id');
        $users = User::query()->whereIn('id', $baris->pluck('user_id')->unique())->get(['id', 'name', 'username', 'role'])->keyBy('id');
        $perangkat = TrustedDevice::query()
            ->whereIn('user_id', $baris->pluck('user_id')->unique())
            ->whereIn('device_id', $baris->pluck('device_id')->unique())
            ->get(['user_id', 'device_id', 'device_name'])
            ->keyBy(fn (TrustedDevice $d) => $d->user_id.'|'.$d->device_id);

        $p->setCollection($baris->map(function (RefreshToken $s) use ($terbaru, $users, $perangkat, $didSaya, $userSaya): array {
            $token = $terbaru->get($s->id);
            $ua = UserAgent::parse($token?->user_agent);

            return [
                'id' => (int) $s->id,
                'pengguna' => $this->pengguna($users->get($s->user_id)),
                'perangkat' => [
                    'nama' => $perangkat->get($s->user_id.'|'.$s->device_id)?->device_name ?: $ua['nama'],
                    'jenis' => $ua['jenis'],
                    'os' => $ua['os'],
                    'peramban' => $ua['peramban'],
                    'sidik' => IdentitasPerangkat::sidik($s->device_id),
                ],
                'ip' => $token?->ip_address,
                'mulai' => Carbon::parse($s->mulai)->toIso8601String(),
                'diperbarui' => Carbon::parse($s->diperbarui)->toIso8601String(),
                'kedaluwarsa' => Carbon::parse($s->kedaluwarsa)->toIso8601String(),
                'jumlahLogin' => (int) $s->jumlah,
                'sesiSaya' => (int) $s->user_id === $userSaya && $s->device_id === $didSaya,
            ];
        }));

        return $p;
    }

    /** @param  ?string  $hasil  berhasil|gagal|diblokir */
    public function riwayatLogin(string $term, ?string $hasil, ?string $dari, ?string $sampai, int $page, int $perPage): LengthAwarePaginator
    {
        $aksi = $hasil !== null ? self::AKSI_LOGIN[$hasil] : array_merge(...array_values(self::AKSI_LOGIN));

        $p = AuditLog::query()
            ->with('user:id,name,username,role')
            ->whereIn('action', $aksi)
            ->whereNotNull('user_id')
            ->when($dari, fn (Builder $q) => $q->where('created_at', '>=', Carbon::parse($dari)->startOfDay()))
            ->when($sampai, fn (Builder $q) => $q->where('created_at', '<=', Carbon::parse($sampai)->endOfDay()))
            ->when($term !== '', function (Builder $q) use ($term): void {
                $like = $this->like($term);
                $q->where(fn (Builder $w) => $w->where('ip_address', 'like', $like)->orWhereHas('user', fn (Builder $u) => $this->cariUser($u, $like)));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $p->setCollection(collect($p->items())->map(function (AuditLog $log): array {
            $ua = UserAgent::parse($log->user_agent);
            $hasil = collect(self::AKSI_LOGIN)->search(fn (array $a) => in_array($log->action, $a, true));

            return [
                'id' => $log->id,
                'waktu' => $log->created_at?->toIso8601String(),
                'pengguna' => $this->pengguna($log->user),
                'hasil' => $hasil ?: 'gagal',
                'keterangan' => $log->description,
                'metode' => $log->payload['metode'] ?? null,
                'perangkat' => ['nama' => $ua['nama'], 'jenis' => $ua['jenis'], 'os' => $ua['os'], 'peramban' => $ua['peramban'], 'sidik' => $log->payload['perangkat'] ?? null],
                'ip' => $log->ip_address,
            ];
        }));

        return $p;
    }

    public function audit(string $term, int $page, int $perPage): LengthAwarePaginator
    {
        $p = AuditLog::query()
            ->with('user:id,name,username,role')
            ->whereIn('action', array_keys(self::LABEL_AUDIT))
            ->when($term !== '', function (Builder $q) use ($term): void {
                $like = $this->like($term);
                $q->where(fn (Builder $w) => $w->whereRaw('LOWER(description) LIKE ?', [$like])->orWhereHas('user', fn (Builder $u) => $this->cariUser($u, $like)));
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $p->setCollection(collect($p->items())->map(fn (AuditLog $log): array => [
            'id' => $log->id,
            'waktu' => $log->created_at?->toIso8601String(),
            'aksi' => $log->action,
            'aksiLabel' => self::LABEL_AUDIT[$log->action] ?? $log->action,
            'keterangan' => $log->description,
            'pelaku' => $this->pengguna($log->user),
            'target' => $log->payload['target'] ?? null,
            'perangkat' => $log->payload['perangkat'] ?? null,
            'ip' => $log->ip_address,
        ]));

        return $p;
    }

    /** Akhiri seluruh sesi aktif akun pada perangkat yang sama dengan sesi $tokenId. */
    public function akhiriSesi(int $tokenId, User $aktor, ?string $didAktor): void
    {
        $token = $this->sesiAktifQuery()->with('user')->find($tokenId);
        if ($token === null) {
            throw ValidationException::withMessages(['sesi' => 'Sesi sudah berakhir atau tidak ditemukan.']);
        }

        $this->pastikanBolehMengelola($token->user, $aktor);
        if ($token->user_id === $aktor->id && $token->device_id === $didAktor) {
            throw ValidationException::withMessages(['sesi' => 'Ini sesi Anda sendiri. Gunakan menu Keluar untuk mengakhirinya.']);
        }

        $jumlah = $this->cabutToken($token->user_id, $token->device_id);
        $nama = $this->namaPerangkat($token->user_id, $token->device_id, $token->user_agent);

        AuditLogService::record($aktor->id, 'device.session.end', "Sesi {$token->user?->username} di {$nama} diakhiri", null, [
            'target' => $this->pengguna($token->user), 'perangkat' => $nama, 'sidik' => IdentitasPerangkat::sidik($token->device_id), 'jumlahToken' => $jumlah,
        ]);
    }

    public function ubahStatus(TrustedDevice $device, bool $diblokir, User $aktor, ?string $didAktor): TrustedDevice
    {
        $device->loadMissing('user');
        $this->pastikanBolehMengelola($device->user, $aktor);

        if ($diblokir && $device->user_id === $aktor->id && $device->device_id === $didAktor) {
            throw ValidationException::withMessages(['diblokir' => 'Anda tidak dapat memblokir perangkat yang sedang Anda pakai.']);
        }

        if ($device->is_trusted === ! $diblokir) {
            return $device;
        }

        DB::transaction(function () use ($device, $diblokir): void {
            $device->update(['is_trusted' => ! $diblokir]);
            if ($diblokir) {
                $this->cabutToken($device->user_id, $device->device_id);
            }
        });

        $nama = $device->device_name ?: UserAgent::parse($device->user_agent)['nama'];
        AuditLogService::record(
            $aktor->id,
            $diblokir ? 'device.block' : 'device.unblock',
            ($diblokir ? 'Perangkat diblokir: ' : 'Blokir perangkat dibuka: ')."{$nama} milik {$device->user?->username}",
            null,
            ['target' => $this->pengguna($device->user), 'perangkat' => $nama, 'sidik' => IdentitasPerangkat::sidik($device->device_id)],
        );

        return $device;
    }

    /** Admin Sistem tidak boleh mengakhiri sesi / memblokir perangkat milik Superadmin. */
    private function pastikanBolehMengelola(?User $target, User $aktor): void
    {
        if ($target?->role === UserRole::Admin && $aktor->role !== UserRole::Admin) {
            throw new AuthorizationException('Hanya Superadmin yang dapat mengelola perangkat milik Superadmin.');
        }
    }

    private function cabutToken(int $userId, string $deviceId): int
    {
        return RefreshToken::query()
            ->where('user_id', $userId)
            ->where('device_id', $deviceId)
            ->where('is_revoked', false)
            ->update(['is_revoked' => true]);
    }

    private function namaPerangkat(int $userId, string $deviceId, ?string $ua): string
    {
        return TrustedDevice::query()->where('user_id', $userId)->where('device_id', $deviceId)->value('device_name')
            ?: UserAgent::parse($ua)['nama'];
    }

    private function sesiAktifQuery(): Builder
    {
        return RefreshToken::query()->where('is_revoked', false)->where('expires_at', '>', now());
    }

    private function punyaSesi(): \Closure
    {
        return fn (QueryBuilder $q) => $q->selectRaw('1')
            ->from('refresh_tokens')
            ->whereColumn('refresh_tokens.user_id', 'trusted_devices.user_id')
            ->whereColumn('refresh_tokens.device_id', 'trusted_devices.device_id')
            ->where('refresh_tokens.is_revoked', false)
            ->where('refresh_tokens.expires_at', '>', now());
    }

    private function cariUser(Builder $u, string $like): void
    {
        $u->where(fn (Builder $w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(username) LIKE ?', [$like]));
    }

    private function like(string $term): string
    {
        return '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
    }

    private function pengguna(?User $u): ?array
    {
        return $u === null ? null : [
            'id' => $u->id,
            'nama' => $u->name,
            'username' => $u->username,
            'role' => $u->role?->value,
            'roleLabel' => $u->role?->label(),
        ];
    }
}
