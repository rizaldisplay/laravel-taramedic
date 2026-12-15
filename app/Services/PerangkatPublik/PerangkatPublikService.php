<?php

namespace App\Services\PerangkatPublik;

use App\Enums\PerangkatPublik\JenisPerangkatPublik;
use App\Enums\PerangkatPublik\StatusPerangkatPublik as Status;
use App\Models\PublicDevice;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\QueueDisplayConfigService;
use App\Support\Perangkat\UserAgent;
use App\Support\PerangkatPublik\KodePairing;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Manajemen Perangkat Publik (Mesin Antrean / Layar Antrean).
 *
 * Dua cara memasangkan perangkat:
 * 1. Kode dari admin: admin mendaftarkan perangkat → kode sekali tampil → diketik di halaman pairing perangkat.
 * 2. QR dari perangkat: perangkat meminta kode (disimpan di cache + cookie rahasia) → admin memindai/mengetik
 *    kode itu, memeriksa, lalu menekan Hubungkan → perangkat menerima token saat polling berikutnya.
 *
 * Token perangkat hanya dikirim sekali lewat cookie HttpOnly; database menyimpan hash-nya.
 */
class PerangkatPublikService
{
    private const CACHE_KODE = 'perangkat-publik:permintaan:';

    private const CACHE_RAHASIA = 'perangkat-publik:rahasia:';

    /** Batas "daring": heartbeat perangkat tiap 2 menit. */
    private const MENIT_DARING = 5;

    public function __construct(private readonly QueueDisplayConfigService $layar) {}

    /* ------------------------------------------------------------------ admin: baca */

    public function list(string $term, ?string $status, ?string $jenis, int $page, int $perPage): LengthAwarePaginator
    {
        $p = PublicDevice::query()
            ->with('pembuat:id,name')
            ->when($status, fn (Builder $q) => $q->where('status', $status))
            ->when($jenis, fn (Builder $q) => $q->where('jenis', $jenis))
            ->when($term !== '', function (Builder $q) use ($term): void {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(fn (Builder $w) => $w->whereRaw('LOWER(nama) LIKE ?', [$like])->orWhere('uuid', 'like', $like));
            })
            ->orderByRaw("CASE status WHEN 'menunggu' THEN 0 WHEN 'aktif' THEN 1 WHEN 'nonaktif' THEN 2 ELSE 3 END")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $unit = $this->labelUnit();
        $p->setCollection(collect($p->items())->map(fn (PublicDevice $d) => $this->format($d, $unit)));

        return $p;
    }

    public function ringkasan(): array
    {
        $per = PublicDevice::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');

        return [
            'total' => (int) $per->sum(),
            ...collect(Status::cases())->mapWithKeys(fn (Status $s) => [$s->value => (int) ($per[$s->value] ?? 0)])->all(),
        ];
    }

    public function opsi(): array
    {
        return [
            'jenis' => array_map(fn (JenisPerangkatPublik $j) => ['value' => $j->value, 'label' => $j->label()], JenisPerangkatPublik::cases()),
            'unit' => $this->layar->units()->values()->all(),
            'status' => array_map(fn (Status $s) => ['value' => $s->value, 'label' => $s->label()], Status::cases()),
            'wajib' => (bool) config('perangkat_publik.wajib'),
        ];
    }

    /* ------------------------------------------------------------------ admin: ubah */

    /** @return array{0: PublicDevice, 1: string} perangkat + kode pairing (plain, sekali tampil) */
    public function daftar(array $data, User $aktor): array
    {
        $this->pastikanUnit($data['unit']);
        $kode = KodePairing::buat();

        $device = PublicDevice::create([
            'uuid' => (string) Str::uuid(),
            'nama' => $data['nama'],
            'jenis' => $data['jenis'],
            'unit' => $data['unit'],
            'status' => Status::Menunggu,
            'kode_hash' => KodePairing::hash($kode),
            'kode_kedaluwarsa_at' => now()->addMinutes($this->ttlKode()),
            'dibuat_oleh' => $aktor->id,
        ]);

        $this->audit($aktor, 'public_device.create', "Perangkat publik {$device->nama} didaftarkan", $device);

        return [$device, $kode];
    }

    public function ubah(PublicDevice $device, array $data, User $aktor): PublicDevice
    {
        $this->pastikanBelumDicabut($device);
        $this->pastikanUnit($data['unit']);

        if ($data['jenis'] !== $device->jenis->value && $device->status !== Status::Menunggu) {
            throw ValidationException::withMessages(['jenis' => 'Jenis perangkat hanya bisa diubah sebelum perangkat terhubung. Gunakan Pair ulang dulu.']);
        }

        $device->fill(['nama' => $data['nama'], 'jenis' => $data['jenis'], 'unit' => $data['unit']]);
        if ($device->isDirty()) {
            $berubah = array_keys($device->getDirty());
            $device->save();
            $this->audit($aktor, 'public_device.update', "Perangkat publik {$device->nama} diubah", $device, ['kolom' => $berubah]);
        }

        return $device;
    }

    /** Pair ulang: token lama tidak berlaku, perangkat menunggu kode baru. */
    public function buatKodeBaru(PublicDevice $device, User $aktor): string
    {
        $this->pastikanBelumDicabut($device);
        $kode = KodePairing::buat();

        $device->update([
            'status' => Status::Menunggu,
            'token_hash' => null,
            'kode_hash' => KodePairing::hash($kode),
            'kode_kedaluwarsa_at' => now()->addMinutes($this->ttlKode()),
        ]);

        $this->audit($aktor, 'public_device.repair', "Kode pairing baru untuk {$device->nama}", $device);

        return $kode;
    }

    public function ubahStatus(PublicDevice $device, bool $aktif, User $aktor): PublicDevice
    {
        $this->pastikanBelumDicabut($device);

        if ($aktif) {
            if ($device->status !== Status::Nonaktif) {
                throw ValidationException::withMessages(['aktif' => 'Hanya perangkat nonaktif yang bisa diaktifkan kembali.']);
            }
            if ($device->token_hash === null) {
                throw ValidationException::withMessages(['aktif' => 'Perangkat belum pernah terhubung. Gunakan Pair ulang.']);
            }
        } elseif ($device->status !== Status::Aktif) {
            throw ValidationException::withMessages(['aktif' => 'Hanya perangkat aktif yang bisa dinonaktifkan.']);
        }

        $device->update(['status' => $aktif ? Status::Aktif : Status::Nonaktif]);
        $this->audit($aktor, $aktif ? 'public_device.activate' : 'public_device.deactivate', ($aktif ? 'Perangkat diaktifkan kembali: ' : 'Perangkat dinonaktifkan: ').$device->nama, $device);

        return $device;
    }

    public function cabut(PublicDevice $device, User $aktor): PublicDevice
    {
        $this->pastikanBelumDicabut($device);

        $device->update([
            'status' => Status::Dicabut,
            'token_hash' => null,
            'kode_hash' => null,
            'kode_kedaluwarsa_at' => null,
            'dicabut_at' => now(),
            'dicabut_oleh' => $aktor->id,
        ]);
        $this->audit($aktor, 'public_device.revoke', "Akses perangkat publik {$device->nama} dicabut", $device);

        return $device;
    }

    /** Admin memeriksa permintaan QR sebelum menghubungkan. */
    public function periksaPermintaan(string $kode): array
    {
        $p = $this->permintaan($kode);
        $ua = UserAgent::parse($p['ua'] ?? null);

        return [
            'kode' => $p['kode'],
            'perangkat' => $ua['nama'],
            'jenisKlien' => $ua['jenis'],
            'ip' => $p['ip'] ?? null,
            'dibuat' => $p['dibuat'],
            'berlakuSampai' => $p['berlakuSampai'],
        ];
    }

    public function hubungkan(PublicDevice $device, string $kode, User $aktor): PublicDevice
    {
        $this->pastikanBelumDicabut($device);
        $p = $this->permintaan($kode);

        // Token lama (perangkat keras sebelumnya) langsung tidak berlaku.
        DB::transaction(fn () => $device->update(['status' => Status::Menunggu, 'token_hash' => null, 'kode_hash' => null, 'kode_kedaluwarsa_at' => null]));

        $p['perangkatId'] = $device->id;
        Cache::put(self::CACHE_KODE.KodePairing::hash($kode), $p, Carbon::parse($p['berlakuSampai']));

        $this->audit($aktor, 'public_device.link', "Perangkat {$device->nama} dihubungkan lewat QR", $device, ['ip' => $p['ip'] ?? null]);

        return $device;
    }

    /* ------------------------------------------------------------------ perangkat (publik) */

    /** Perangkat mengetik kode dari admin. @return array{0: PublicDevice, 1: string} perangkat + token plain */
    public function aktivasiDenganKode(string $kode, Request $request): array
    {
        $device = PublicDevice::query()
            ->where('status', Status::Menunggu)
            ->where('kode_hash', KodePairing::hash($kode))
            ->where('kode_kedaluwarsa_at', '>', now())
            ->first();

        if ($device === null) {
            throw ValidationException::withMessages(['kode' => 'Kode tidak valid atau sudah kedaluwarsa. Minta kode baru ke admin.']);
        }

        $token = $this->pasangkan($device, $request);
        AuditLogService::record(null, 'public_device.paired', "Perangkat {$device->nama} terhubung dengan kode", $request, ['perangkat' => $device->uuid]);

        return [$device, $token];
    }

    /** @return array{kode: string, berlakuSampai: string, rahasia: string} */
    public function mintaPermintaan(Request $request): array
    {
        $kode = KodePairing::buat();
        $rahasia = Str::random(48);
        $sampai = now()->addMinutes((int) config('perangkat_publik.permintaan_ttl'));

        Cache::put(self::CACHE_KODE.KodePairing::hash($kode), [
            'kode' => $kode,
            'rahasia' => hash('sha256', $rahasia),
            'ip' => $request->ip(),
            'ua' => mb_substr((string) $request->userAgent(), 0, 500),
            'dibuat' => now()->toIso8601String(),
            'berlakuSampai' => $sampai->toIso8601String(),
            'perangkatId' => null,
        ], $sampai);
        Cache::put(self::CACHE_RAHASIA.hash('sha256', $rahasia), KodePairing::hash($kode), $sampai);

        return ['kode' => $kode, 'berlakuSampai' => $sampai->toIso8601String(), 'rahasia' => $rahasia];
    }

    /** @return array{status: 'menunggu'|'terhubung'|'kedaluwarsa', kode?: string, berlakuSampai?: string, device?: PublicDevice, token?: string} */
    public function cekPermintaan(?string $rahasia, Request $request): array
    {
        $hashKode = $rahasia ? Cache::get(self::CACHE_RAHASIA.hash('sha256', $rahasia)) : null;
        $p = $hashKode ? Cache::get(self::CACHE_KODE.$hashKode) : null;

        if (! is_array($p) || ! hash_equals($p['rahasia'], hash('sha256', (string) $rahasia))) {
            return ['status' => 'kedaluwarsa'];
        }

        if ($p['perangkatId'] === null) {
            return ['status' => 'menunggu', 'kode' => $p['kode'], 'berlakuSampai' => $p['berlakuSampai']];
        }

        Cache::forget(self::CACHE_KODE.$hashKode);
        Cache::forget(self::CACHE_RAHASIA.hash('sha256', (string) $rahasia));

        $device = PublicDevice::query()->find($p['perangkatId']);
        if ($device === null || $device->status === Status::Dicabut) {
            return ['status' => 'kedaluwarsa'];
        }

        $token = $this->pasangkan($device, $request);
        AuditLogService::record(null, 'public_device.paired', "Perangkat {$device->nama} terhubung lewat QR", $request, ['perangkat' => $device->uuid]);

        return ['status' => 'terhubung', 'device' => $device, 'token' => $token];
    }

    /**
     * Token perangkat dari cookie HttpOnly (utama, bila frontend & API satu site) atau header
     * `X-Perangkat-Token` (cadangan bila beda site, mis. 127.0.0.1 vs localhost / domain berbeda).
     */
    public function tokenDari(Request $request): ?string
    {
        $cookie = $request->cookie((string) config('perangkat_publik.cookie_token'));
        $header = $request->header('X-Perangkat-Token');

        return is_string($cookie) && $cookie !== '' ? $cookie : (is_string($header) && $header !== '' ? $header : null);
    }

    public function dariRequest(Request $request): ?PublicDevice
    {
        return $this->dariToken($this->tokenDari($request));
    }

    /** Perangkat dari token (status apa pun selain dicabut), atau null. */
    public function dariToken(?string $token): ?PublicDevice
    {
        if (! is_string($token) || strlen($token) !== 64) {
            return null;
        }

        return PublicDevice::query()->where('token_hash', KodePairing::hashToken($token))->first();
    }

    public function tandaiAktif(PublicDevice $device, Request $request): void
    {
        if ($device->terakhir_aktif_at !== null && $device->terakhir_aktif_at->gt(now()->subMinute())) {
            return; // cukup sekali per menit
        }

        $device->forceFill([
            'terakhir_aktif_at' => now(),
            'ip_terakhir' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ])->saveQuietly();
    }

    /** Data yang boleh dilihat perangkat itu sendiri (tanpa id internal/IP). */
    public function profilPerangkat(PublicDevice $device): array
    {
        return [
            'nama' => $device->nama,
            'jenis' => $device->jenis->value,
            'jenisLabel' => $device->jenis->label(),
            'unit' => $device->unit,
            'unitLabel' => $this->labelUnit()[$device->unit] ?? $device->unit,
            'status' => $device->status->value,
        ];
    }

    public function format(PublicDevice $d, ?array $unit = null): array
    {
        $unit ??= $this->labelUnit();
        $kodeAktif = $d->status === Status::Menunggu && $d->kode_kedaluwarsa_at?->isFuture();

        return [
            'id' => $d->id,
            'uuid' => $d->uuid,
            'nama' => $d->nama,
            'jenis' => $d->jenis->value,
            'jenisLabel' => $d->jenis->label(),
            'unit' => $d->unit,
            'unitLabel' => $unit[$d->unit] ?? $d->unit,
            'status' => $d->status->value,
            'statusLabel' => $d->status->label(),
            'kodeBerlakuSampai' => $kodeAktif ? $d->kode_kedaluwarsa_at->toIso8601String() : null,
            'pernahTerhubung' => $d->terhubung_at !== null,
            'daring' => $d->status === Status::Aktif && $d->terakhir_aktif_at?->gt(now()->subMinutes(self::MENIT_DARING)) === true,
            'terhubungAt' => $d->terhubung_at?->toIso8601String(),
            'terakhirAktifAt' => $d->terakhir_aktif_at?->toIso8601String(),
            'ipTerakhir' => $d->ip_terakhir,
            'klien' => $d->user_agent ? UserAgent::parse($d->user_agent)['nama'] : null,
            'dibuatOleh' => $d->pembuat?->name,
            'dibuat' => $d->created_at?->toIso8601String(),
            'dicabutAt' => $d->dicabut_at?->toIso8601String(),
        ];
    }

    /* ------------------------------------------------------------------ internal */

    private function pasangkan(PublicDevice $device, Request $request): string
    {
        $token = KodePairing::token();

        $device->forceFill([
            'status' => Status::Aktif,
            'token_hash' => KodePairing::hashToken($token),
            'kode_hash' => null,
            'kode_kedaluwarsa_at' => null,
            'terhubung_at' => now(),
            'terakhir_aktif_at' => now(),
            'ip_terakhir' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500),
        ])->save();

        return $token;
    }

    private function permintaan(string $kode): array
    {
        $p = Cache::get(self::CACHE_KODE.KodePairing::hash($kode));
        if (! is_array($p)) {
            throw ValidationException::withMessages(['kode' => 'Kode tidak ditemukan atau sudah kedaluwarsa. Muat ulang kode di layar perangkat.']);
        }
        if ($p['perangkatId'] !== null) {
            throw ValidationException::withMessages(['kode' => 'Kode ini sudah dipakai untuk menghubungkan perangkat.']);
        }

        return $p;
    }

    private function pastikanBelumDicabut(PublicDevice $device): void
    {
        if ($device->status === Status::Dicabut) {
            throw ValidationException::withMessages(['status' => 'Akses perangkat ini sudah dicabut. Daftarkan sebagai perangkat baru.']);
        }
    }

    private function pastikanUnit(string $unit): void
    {
        if (! $this->layar->isValidUnit($unit)) {
            throw ValidationException::withMessages(['unit' => 'Unit layanan tidak dikenal atau nonaktif.']);
        }
    }

    /** @return array<string, string> */
    private function labelUnit(): array
    {
        return $this->layar->units()->pluck('label', 'value')->all();
    }

    private function ttlKode(): int
    {
        return max(5, (int) config('perangkat_publik.kode_ttl'));
    }

    private function audit(User $aktor, string $aksi, string $keterangan, PublicDevice $device, array $tambahan = []): void
    {
        AuditLogService::record($aktor->id, $aksi, $keterangan, null, ['perangkat' => $device->uuid, 'nama' => $device->nama] + $tambahan);
    }
}
