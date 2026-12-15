<?php

namespace App\Services\UnitPoli;

use App\DTOs\Masterdata\UnitPoliData;
use App\Enums\Masterdata\UnitPoli\JenisUnit;
use App\Enums\Masterdata\UnitPoli\ModeLayanan;
use App\Enums\Masterdata\UnitPoli\StatusUnit;
use App\Enums\UserRole;
use App\Exceptions\UnitPoliConflictException;
use App\Models\Counter;
use App\Models\Doctor;
use App\Models\Poli;
use App\Models\ServiceLocation;
use App\Models\User;
use App\Models\Visit;
use App\Models\WorkerPlacement;
use App\Services\AuditLogService;
use App\Services\UnitPoliService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Manajemen Klinik > Organisasi > Unit & Poli: keterkaitan unit dengan data lain, ekspor, dan impor CSV.
 * Pembuatan/pengubahan tetap lewat UnitPoliService (aturan nonaktif + event audit yang sama).
 */
class UnitPoliKelolaService
{
    /** Kolom CSV (sama untuk template, ekspor, dan impor). Ubah bersama `csvUnitPoli.ts` frontend. */
    public const KOLOM = ['kode', 'nama', 'jenis', 'deskripsi', 'untuk_antrean', 'status'];

    public const MAKS_BARIS = 500;

    public function __construct(private readonly UnitPoliService $unitPoli) {}

    /**
     * Data yang merujuk unit ini: dokter, penempatan tenaga kesehatan aktif, loket, lokasi pelayanan, akun staf.
     * Tanpa data pasien; nama tenaga kesehatan memakai nama tampilan bergelar.
     */
    public function keterkaitan(Poli $poli): array
    {
        $hariIni = now(config('sdmk.timezone', 'Asia/Jakarta'))->toDateString();

        $dokter = Doctor::query()->with('healthWorker')->where('poli_id', $poli->id)->orderByDesc('is_active')->orderBy('name')->get();
        $penempatan = WorkerPlacement::query()
            ->with('healthWorker')
            ->where('poli_id', $poli->id)
            ->where('status', 'Aktif')
            ->whereDate('tanggal_mulai', '<=', $hariIni)
            ->where(fn ($q) => $q->whereNull('tanggal_berakhir')->orWhereDate('tanggal_berakhir', '>=', $hariIni))
            ->get();
        $loket = Counter::query()->where('poli_id', $poli->id)->orderBy('name')->get(['id', 'name', 'is_active']);
        $lokasi = ServiceLocation::query()->where('poli_id', $poli->id)->orderBy('name')->get(['id', 'kode', 'name', 'is_active']);

        return [
            'dokter' => $dokter->map(fn (Doctor $d): array => ['id' => $d->id, 'nama' => $d->displayName(), 'aktif' => (bool) $d->is_active])->values(),
            'penempatan' => $penempatan
                ->map(fn (WorkerPlacement $p): array => ['id' => $p->id, 'nama' => $p->healthWorker?->displayName() ?? '-', 'peran' => $p->peran, 'jabatan' => $p->jabatan])
                ->sortBy('nama')->values(),
            'loket' => $loket->map(fn (Counter $c): array => ['id' => $c->id, 'nama' => $c->name, 'aktif' => (bool) $c->is_active])->values(),
            'lokasi' => $lokasi->map(fn (ServiceLocation $l): array => ['id' => $l->id, 'kode' => $l->kode, 'nama' => $l->name, 'aktif' => (bool) $l->is_active])->values(),
            'akunStaf' => User::query()->where('unit_kerja_id', $poli->id)->where('is_active', true)->count(),
        ];
    }

    /* ---------------------------------------------------------------- Pengaturan unit */

    /** Mode layanan, kuota harian (+ pemakaian hari ini), akun staf yang ditugaskan, dan penempatan SDMK. */
    public function pengaturan(Poli $poli): array
    {
        $hariIni = now(config('sdmk.timezone', 'Asia/Jakarta'))->toDateString();
        $mode = $poli->mode_layanan ?? ModeLayanan::Hybrid;
        $kait = $this->keterkaitan($poli);

        return [
            'modeLayanan' => $mode->value,
            'kuotaHarian' => $poli->kuota_harian,
            'kunjunganHariIni' => Visit::query()->where('poli_id', $poli->id)->whereDate('visit_date', $hariIni)->where('status', '!=', 'Batal')->count(),
            'petugas' => User::query()->where('unit_kerja_id', $poli->id)->orderBy('name')->get()->map(fn (User $u): array => $this->formatPetugas($u))->values(),
            'tenagaKesehatan' => $kait['penempatan'],
            'dokter' => $kait['dokter'],
        ];
    }

    /** @return list<array{value: string, label: string, keterangan: string}> */
    public static function opsiMode(): array
    {
        return array_map(fn (ModeLayanan $m): array => ['value' => $m->value, 'label' => $m->label(), 'keterangan' => $m->keterangan()], ModeLayanan::cases());
    }

    /** @param  array{mode_layanan: string, kuota_harian: ?int}  $data */
    public function simpanPengaturan(Poli $poli, array $data, User $aktor): array
    {
        $lama = ['mode_layanan' => ($poli->mode_layanan ?? ModeLayanan::Hybrid)->value, 'kuota_harian' => $poli->kuota_harian];
        $poli->update($data);

        AuditLogService::record($aktor->id, 'unit_poli.settings.update', 'Pengaturan unit diubah: '.$poli->name, null, [
            'poli_id' => $poli->id, 'sebelum' => $lama, 'sesudah' => $data,
        ]);

        return $this->pengaturan($poli->refresh());
    }

    /** Akun staf aktif untuk dipilih (nama/username), dengan unit kerja saat ini. Maks. 20. */
    public function cariPetugas(string $q): array
    {
        $like = '%'.addcslashes($q, '%_\\').'%';

        return User::query()
            ->with('unitKerja:id,name')
            ->where('is_active', true)
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', $like)->orWhere('username', 'like', $like)))
            ->orderBy('name')
            ->limit(20)
            ->get()
            ->map(fn (User $u): array => $this->formatPetugas($u))
            ->values()
            ->all();
    }

    /** Pindahkan unit kerja akun ke unit ini (sama dengan kolom Unit kerja di Pengguna & Hak Akses). */
    public function tugaskan(Poli $poli, User $target, User $aktor): array
    {
        $this->pastikanBolehUbahAkun($target, $aktor);
        $asal = $target->unit_kerja_id;
        if ($asal !== $poli->id) {
            $target->forceFill(['unit_kerja_id' => $poli->id])->save();
            AuditLogService::record($aktor->id, 'user.placement.update', "Unit kerja {$target->username} diubah dari Unit & Poli", null, [
                'user_id' => $target->id, 'unit_kerja_sebelum' => $asal, 'unit_kerja_sesudah' => $poli->id,
            ]);
        }

        return $this->formatPetugas($target->load('unitKerja:id,name'));
    }

    public function lepas(Poli $poli, User $target, User $aktor): void
    {
        if ($target->unit_kerja_id !== $poli->id) {
            throw ValidationException::withMessages(['userId' => 'Akun ini tidak ditugaskan di unit ini.']);
        }
        $this->pastikanBolehUbahAkun($target, $aktor);
        $target->forceFill(['unit_kerja_id' => null])->save();

        AuditLogService::record($aktor->id, 'user.placement.update', "Unit kerja {$target->username} dilepas dari Unit & Poli", null, [
            'user_id' => $target->id, 'unit_kerja_sebelum' => $poli->id, 'unit_kerja_sesudah' => null,
        ]);
    }

    /** Admin Sistem tidak boleh mengubah akun Superadmin (sama dengan aturan perangkat pegawai). */
    private function pastikanBolehUbahAkun(User $target, User $aktor): void
    {
        if ($target->role === UserRole::Admin && $aktor->role !== UserRole::Admin) {
            throw new AuthorizationException('Hanya Superadmin yang bisa memindahkan akun Superadmin.');
        }
        if (! $target->isActive()) {
            throw ValidationException::withMessages(['userId' => 'Akun nonaktif tidak bisa ditugaskan.']);
        }
    }

    private function formatPetugas(User $u): array
    {
        return [
            'id' => $u->id,
            'nama' => $u->name,
            'username' => $u->username,
            'peran' => $u->role->label(),
            'profesi' => $u->profesi,
            'jabatan' => $u->jabatan,
            'aktif' => $u->isActive(),
            'unitKerjaId' => $u->unit_kerja_id,
            'unitKerja' => $u->relationLoaded('unitKerja') ? $u->unitKerja?->name : null,
        ];
    }

    /** @param  array{search?: ?string, status?: ?string, jenis?: ?string}  $f */
    public function ekspor(array $f): StreamedResponse
    {
        $query = Poli::query()
            ->when($f['search'] ?? null, fn ($q, $s) => $q->search($s))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('is_active', $s === StatusUnit::Aktif->value))
            ->when($f['jenis'] ?? null, fn ($q, $j) => $q->where('jenis', $j))
            ->orderBy('name');

        // Sel diawali = + - @ dianggap rumus oleh Excel: beri awalan apostrof.
        $aman = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($query, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::KOLOM);
            $query->lazy(500)->each(fn (Poli $p) => fputcsv($out, array_map($aman, [
                $p->kode, $p->name, $p->jenis->value, $p->deskripsi ?? '', $p->untuk_antrean ? 'ya' : 'tidak',
                $p->is_active ? StatusUnit::Aktif->value : StatusUnit::Nonaktif->value,
            ])));
            fclose($out);
        }, 'unit-poli-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Upsert per kode. Setiap baris divalidasi dengan aturan form yang sama; baris gagal dilaporkan
     * tanpa menggagalkan baris lain. Sel kosong pada unit yang sudah ada tidak menimpa nilai lama.
     *
     * @param  list<array<string, mixed>>  $baris
     * @return array{dibuat: int, diubah: int, gagal: list<array{baris: int, kode: string, pesan: string}>}
     */
    public function impor(array $baris, ?int $userId): array
    {
        $hasil = ['dibuat' => 0, 'diubah' => 0, 'gagal' => []];

        foreach ($baris as $i => $b) {
            // Nomor baris di file asal (dikirim frontend; baris kosong dilewati), atau posisi + 2 (baris 1 = judul).
            $nomor = isset($b['baris']) && is_numeric($b['baris']) ? (int) $b['baris'] : $i + 2;
            $kode = strtoupper(trim((string) ($b['kode'] ?? '')));
            $lama = $kode !== '' ? Poli::query()->where('kode', $kode)->first() : null;

            try {
                $data = $this->validasiBaris($b, $kode, $lama);
                if ($lama) {
                    $this->unitPoli->update($lama, $data, $userId);
                    $hasil['diubah']++;
                } else {
                    $this->unitPoli->register($data, $userId);
                    $hasil['dibuat']++;
                }
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $nomor, 'kode' => $kode, 'pesan' => collect($e->errors())->flatten()->first() ?? 'Data tidak valid.'];
            } catch (UnitPoliConflictException $e) {
                $hasil['gagal'][] = ['baris' => $nomor, 'kode' => $kode, 'pesan' => $e->getMessage()];
            }
        }

        return $hasil;
    }

    private function validasiBaris(array $b, string $kode, ?Poli $lama): UnitPoliData
    {
        $teks = fn (string $k) => trim((string) ($b[$k] ?? ''));
        $jenis = $this->cocokkan($teks('jenis'), JenisUnit::values());
        $status = $this->cocokkan($teks('status'), StatusUnit::values());
        $antrean = strtolower($teks('untuk_antrean'));

        $input = [
            'kode' => $kode,
            'nama' => $teks('nama') !== '' ? $teks('nama') : $lama?->name,
            'jenis' => $jenis ?? ($teks('jenis') === '' ? $lama?->jenis->value : $teks('jenis')),
            'deskripsi' => $teks('deskripsi') !== '' ? $teks('deskripsi') : $lama?->deskripsi,
            'untukAntrean' => match (true) {
                in_array($antrean, ['ya', 'y', '1', 'true'], true) => true,
                in_array($antrean, ['tidak', 't', '0', 'false'], true) => false,
                $antrean === '' => $lama?->untuk_antrean ?? true,
                default => $antrean,
            },
            'status' => $status ?? ($teks('status') === '' ? ($lama ? ($lama->is_active ? 'Aktif' : 'Nonaktif') : 'Aktif') : $teks('status')),
        ];

        $v = Validator::make($input, [
            'kode' => ['required', 'regex:/^[A-Z0-9][A-Z0-9-]{1,19}$/'],
            'nama' => ['required', 'string', 'min:2', 'max:100', Rule::unique('polis', 'name')->ignore($lama?->id)],
            'jenis' => ['required', Rule::enum(JenisUnit::class)],
            'deskripsi' => ['nullable', 'string', 'max:255'],
            'untukAntrean' => ['required', 'boolean'],
            'status' => ['required', Rule::enum(StatusUnit::class)],
        ], [
            'kode.regex' => 'Kode hanya huruf besar, angka, dan tanda hubung (2–20 karakter).',
            'nama.unique' => 'Nama sudah dipakai unit lain.',
            'jenis.enum' => 'Jenis harus salah satu: '.implode(', ', JenisUnit::values()).'.',
            'status.enum' => 'Status harus Aktif atau Nonaktif.',
            'untukAntrean.boolean' => 'Kolom untuk_antrean diisi ya atau tidak.',
        ], ['kode' => 'kode', 'nama' => 'nama', 'jenis' => 'jenis', 'deskripsi' => 'deskripsi', 'untukAntrean' => 'untuk_antrean', 'status' => 'status'])->validate();

        return UnitPoliData::fromArray([...$v, 'fasyankesId' => $lama?->facility_id]);
    }

    /** Cocokkan teks bebas ("rawat inap", "AKTIF") ke nilai enum, atau null. */
    private function cocokkan(string $teks, array $nilai): ?string
    {
        foreach ($nilai as $n) {
            if (strcasecmp($teks, $n) === 0) {
                return $n;
            }
        }

        return null;
    }
}
