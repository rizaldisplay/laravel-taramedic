<?php

namespace App\Services\Sdmk;

use App\Enums\SdmkReferenceType as T;
use App\Models\SdmkReference;
use App\Models\WorkerPlacement;
use App\Services\AuditLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Master Divisi & Jabatan = baris sdmk_references bertipe `divisi` / `jabatan`.
 * - `value` dibuat sekali saat pembuatan dan tidak pernah berubah (disimpan di worker_placements.jabatan);
 *   `code` (kode tampil) dan `label` (nama) boleh diubah.
 * - Jabatan terhubung ke satu divisi lewat `parent_value` = value divisi.
 * - Nonaktif = tidak muncul di pilihan formulir SDMK (SdmkOptionsService), nilai lama di penempatan tetap.
 * - Baris lama tanpa `code` (seed awal) memakai kode turunan dari value: `kepala_unit` -> `KEPALA-UNIT`.
 */
final class DivisiJabatanService
{
    public const KOLOM = [
        'divisi' => ['kode', 'nama_divisi', 'keterangan', 'status'],
        'jabatan' => ['kode', 'kode_divisi', 'nama_divisi', 'nama_jabatan', 'keterangan', 'status'],
    ];

    /** @param  array{search: ?string, status: ?string, divisiId: ?int}  $f */
    public function list(T $jenis, array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->query($jenis, $f)->orderBy('label')->orderBy('id')->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array{divisi: array{aktif: int, total: int}, jabatan: array{aktif: int, total: int}} */
    public function ringkasan(): array
    {
        $hitung = fn (T $t) => [
            'aktif' => SdmkReference::query()->where('type', $t->value)->where('is_active', true)->count(),
            'total' => SdmkReference::query()->where('type', $t->value)->count(),
        ];

        return ['divisi' => $hitung(T::Divisi), 'jabatan' => $hitung(T::Jabatan)];
    }

    /**
     * Divisi induk untuk sekumpulan jabatan, dikunci per value.
     *
     * @param  iterable<SdmkReference>  $jabatan
     * @return Collection<string, SdmkReference>
     */
    public function divisiUntuk(iterable $jabatan): Collection
    {
        $values = collect($jabatan)->pluck('parent_value')->filter()->unique()->values();

        return $values->isEmpty() ? collect() : SdmkReference::query()
            ->where('type', T::Divisi->value)->whereIn('value', $values)->get()->keyBy('value');
    }

    public static function kode(SdmkReference $r): string
    {
        return $r->code ?: strtoupper(str_replace('_', '-', $r->value));
    }

    public function find(T $jenis, int $id): SdmkReference
    {
        return SdmkReference::query()->where('type', $jenis->value)->findOrFail($id);
    }

    /** @param  array{kode: ?string, nama: string, keterangan: ?string, divisiId: ?int}  $d */
    public function create(T $jenis, array $d, ?int $userId): SdmkReference
    {
        $divisi = $jenis === T::Jabatan ? $this->divisiAktif($d['divisiId'], null) : null;
        $kode = $d['kode'] ?? $this->kodeOtomatis($jenis, $d['nama']);
        $this->pastikanUnik($jenis, $kode, $d['nama'], $divisi?->value, null);

        $ref = DB::transaction(fn () => SdmkReference::create([
            'type' => $jenis->value,
            'value' => $this->valueBaru($jenis, $kode),
            'label' => $d['nama'],
            'code' => $kode,
            'description' => $d['keterangan'],
            'parent_value' => $divisi?->value,
            'is_active' => true,
            'sort' => 0,
        ]));

        AuditLogService::record($userId, "{$jenis->value}.create", ucfirst($jenis->value)." {$ref->label} ({$kode}) ditambahkan.", null, ['id' => $ref->id]);

        return $ref;
    }

    /** @param  array{kode: ?string, nama: string, keterangan: ?string, divisiId: ?int}  $d */
    public function update(SdmkReference $ref, array $d, ?int $userId): SdmkReference
    {
        $jenis = T::from($ref->type);
        $divisi = $jenis === T::Jabatan ? $this->divisiAktif($d['divisiId'], $ref->parent_value) : null;
        $kode = $d['kode'] ?? self::kode($ref);
        $this->pastikanUnik($jenis, $kode, $d['nama'], $divisi?->value, $ref->id);

        $ref->fill(['code' => $kode, 'label' => $d['nama'], 'description' => $d['keterangan']]);
        if ($jenis === T::Jabatan) {
            $ref->parent_value = $divisi?->value;
        }
        $berubah = array_keys($ref->getDirty());
        $ref->save();

        if ($berubah !== []) {
            AuditLogService::record($userId, "{$jenis->value}.update", ucfirst($jenis->value)." {$ref->label} ({$kode}) diubah.", null, ['id' => $ref->id, 'kolom' => $berubah]);
        }

        return $ref;
    }

    public function setStatus(SdmkReference $ref, bool $aktif, ?int $userId): SdmkReference
    {
        if ($ref->is_active === $aktif) {
            return $ref;
        }
        $jenis = T::from($ref->type);

        if ($jenis === T::Divisi && ! $aktif) {
            $jumlah = SdmkReference::query()->where('type', T::Jabatan->value)->where('parent_value', $ref->value)->where('is_active', true)->count();
            if ($jumlah > 0) {
                throw ValidationException::withMessages(['status' => "Masih ada {$jumlah} jabatan aktif di divisi ini. Nonaktifkan atau pindahkan jabatan tersebut terlebih dahulu."]);
            }
        }
        if ($jenis === T::Jabatan && $aktif) {
            $divisiAktif = $ref->parent_value && SdmkReference::query()->where('type', T::Divisi->value)->where('value', $ref->parent_value)->where('is_active', true)->exists();
            if (! $divisiAktif) {
                throw ValidationException::withMessages(['status' => 'Divisi jabatan ini belum diisi atau sedang nonaktif. Ubah divisinya ke divisi aktif terlebih dahulu.']);
            }
        }

        $ref->update(['is_active' => $aktif]);
        $kata = $aktif ? 'diaktifkan' : 'dinonaktifkan';
        AuditLogService::record($userId, "{$jenis->value}.status", ucfirst($jenis->value)." {$ref->label} {$kata}.", null, ['id' => $ref->id, 'aktif' => $aktif]);

        return $ref;
    }

    /** Jumlah penempatan SDMK yang memakai jabatan ini (informasi saat menonaktifkan). */
    public function jumlahPenempatan(SdmkReference $jabatan): int
    {
        return WorkerPlacement::query()->where('jabatan', $jabatan->value)->count();
    }

    /** @param  array{search: ?string, status: ?string, divisiId: ?int}  $f */
    public function ekspor(T $jenis, array $f): StreamedResponse
    {
        $rows = $this->query($jenis, $f)->orderBy('label')->orderBy('id')->limit(5000)->get();
        $divisi = $jenis === T::Jabatan ? $this->divisiUntuk($rows) : collect();
        // Sel diawali = + - @ dianggap rumus oleh Excel: beri awalan apostrof.
        $aman = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
        $kolom = self::KOLOM[$jenis->value];

        return response()->streamDownload(function () use ($rows, $divisi, $aman, $jenis, $kolom) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $kolom);
            foreach ($rows as $r) {
                $status = $r->is_active ? 'aktif' : 'nonaktif';
                $baris = $jenis === T::Divisi
                    ? [self::kode($r), $r->label, $r->description ?? '', $status]
                    : [self::kode($r), ($d = $divisi->get($r->parent_value)) ? self::kode($d) : '', $d?->label ?? '', $r->label, $r->description ?? '', $status];
                fputcsv($out, array_map($aman, $baris));
            }
            fclose($out);
        }, "master-{$jenis->value}-".now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Upsert per kode, berurutan. Sel kosong pada data yang sudah ada tidak menimpa nilai lama.
     * Baris gagal dilaporkan tanpa menggagalkan baris lain.
     *
     * @param  list<array<string, mixed>>  $baris
     * @return array{dibuat: int, diperbarui: int, tidakBerubah: int, gagal: list<array{baris: int, kode: string, pesan: string}>}
     */
    public function impor(T $jenis, array $baris, ?int $userId): array
    {
        $hasil = ['dibuat' => 0, 'diperbarui' => 0, 'tidakBerubah' => 0, 'gagal' => []];
        $kolomNama = $jenis === T::Divisi ? 'nama_divisi' : 'nama_jabatan';

        foreach ($baris as $i => $b) {
            $nomor = isset($b['baris']) && is_numeric($b['baris']) ? (int) $b['baris'] : $i + 2;
            $teks = fn (string $k) => trim((string) ($b[$k] ?? ''));
            $kode = strtoupper($teks('kode'));

            try {
                if ($kode !== '' && ! preg_match('/^[A-Z0-9][A-Z0-9-]{1,29}$/', $kode)) {
                    throw ValidationException::withMessages(['kode' => 'Kode hanya huruf besar, angka, dan tanda hubung (2-30 karakter).']);
                }
                $status = strtolower($teks('status'));
                if ($status !== '' && ! in_array($status, ['aktif', 'nonaktif'], true)) {
                    throw ValidationException::withMessages(['status' => 'Status harus aktif atau nonaktif.']);
                }
                $nama = $teks($kolomNama);
                if (mb_strlen($nama) === 1 || mb_strlen($nama) > 100) {
                    throw ValidationException::withMessages(['nama' => 'Nama harus 2-100 karakter.']);
                }
                $lama = $kode !== '' ? $this->cariKode($jenis, $kode) : null;
                $divisiId = $jenis === T::Jabatan ? $this->divisiImpor($teks('kode_divisi'), $teks('nama_divisi'))?->id : null;

                if ($lama) {
                    $d = [
                        'kode' => $kode,
                        'nama' => $nama !== '' ? $nama : $lama->label,
                        'keterangan' => $teks('keterangan') !== '' ? $teks('keterangan') : $lama->description,
                        'divisiId' => $jenis === T::Jabatan ? ($divisiId ?? $this->idDivisi($lama->parent_value)) : null,
                    ];
                    $sebelum = [$lama->code, $lama->label, $lama->description, $lama->parent_value, $lama->is_active];
                    if ($jenis === T::Jabatan && $d['divisiId'] === null) {
                        throw ValidationException::withMessages(['kode_divisi' => 'Divisi tidak ditemukan. Isi kode_divisi atau nama_divisi.']);
                    }
                    $ref = $this->update($lama, $d, $userId);
                    if ($status !== '') {
                        $ref = $this->setStatus($ref, $status === 'aktif', $userId);
                    }
                    $sebelum === [$ref->code, $ref->label, $ref->description, $ref->parent_value, $ref->is_active] ? $hasil['tidakBerubah']++ : $hasil['diperbarui']++;
                } else {
                    if ($nama === '') {
                        throw ValidationException::withMessages(['nama' => "Kolom {$kolomNama} wajib diisi untuk data baru."]);
                    }
                    if ($jenis === T::Jabatan && $divisiId === null) {
                        throw ValidationException::withMessages(['kode_divisi' => 'Divisi tidak ditemukan. Isi kode_divisi atau nama_divisi dengan divisi yang sudah ada.']);
                    }
                    $ref = $this->create($jenis, ['kode' => $kode !== '' ? $kode : null, 'nama' => $nama, 'keterangan' => $teks('keterangan') ?: null, 'divisiId' => $divisiId], $userId);
                    if ($status === 'nonaktif') {
                        $this->setStatus($ref, false, $userId);
                    }
                    $hasil['dibuat']++;
                }
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $nomor, 'kode' => $kode, 'pesan' => collect($e->errors())->flatten()->first() ?? 'Data tidak valid.'];
            }
        }

        AuditLogService::record($userId, "{$jenis->value}.import", "Impor master {$jenis->value}: {$hasil['dibuat']} dibuat, {$hasil['diperbarui']} diperbarui, ".count($hasil['gagal']).' gagal.');

        return $hasil;
    }

    // ---------------------------------------------------------------------------------------------

    /** @param  array{search: ?string, status: ?string, divisiId: ?int}  $f */
    private function query(T $jenis, array $f): Builder
    {
        return SdmkReference::query()->where('type', $jenis->value)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('is_active', $s === 'aktif'))
            ->when($jenis === T::Jabatan && ($f['divisiId'] ?? null), function ($q) use ($f) {
                $q->where('parent_value', SdmkReference::query()->where('type', T::Divisi->value)->whereKey($f['divisiId'])->value('value') ?? '__tidak_ada__');
            })
            ->when($f['search'] ?? null, function ($q, $s) use ($jenis) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($s)).'%';
                $kodeTurunan = "UPPER(REPLACE(value, '_', '-'))";
                $q->where(function ($w) use ($like, $jenis, $kodeTurunan) {
                    $w->whereRaw('LOWER(label) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(code) LIKE ?', [$like])
                        ->orWhereRaw("(code IS NULL AND LOWER({$kodeTurunan}) LIKE ?)", [$like])
                        ->orWhereRaw('LOWER(description) LIKE ?', [$like]);
                    if ($jenis === T::Jabatan) {
                        $w->orWhereIn('parent_value', SdmkReference::query()->select('value')->where('type', T::Divisi->value)->whereRaw('LOWER(label) LIKE ?', [$like]));
                    }
                });
            });
    }

    /** Divisi harus ada dan aktif, kecuali sama dengan divisi jabatan saat ini (boleh dipertahankan). */
    private function divisiAktif(?int $id, ?string $valueSekarang): SdmkReference
    {
        $d = $id ? SdmkReference::query()->where('type', T::Divisi->value)->find($id) : null;
        if (! $d || (! $d->is_active && $d->value !== $valueSekarang)) {
            throw ValidationException::withMessages(['divisiId' => 'Divisi tidak ditemukan atau sedang nonaktif.']);
        }

        return $d;
    }

    private function pastikanUnik(T $jenis, string $kode, string $nama, ?string $divisi, ?int $abaikanId): void
    {
        if ($this->cariKode($jenis, $kode, $abaikanId)) {
            throw ValidationException::withMessages(['kode' => "Kode {$kode} sudah digunakan."]);
        }
        $namaSama = SdmkReference::query()->where('type', $jenis->value)
            ->whereRaw('LOWER(label) = ?', [mb_strtolower($nama)])
            ->when($jenis === T::Jabatan, fn ($q) => $q->where('parent_value', $divisi))
            ->when($abaikanId, fn ($q) => $q->whereKeyNot($abaikanId))->exists();
        if ($namaSama) {
            throw ValidationException::withMessages(['nama' => $jenis === T::Divisi ? 'Nama divisi sudah digunakan.' : 'Nama jabatan sudah ada di divisi ini.']);
        }
    }

    private function cariKode(T $jenis, string $kode, ?int $abaikanId = null): ?SdmkReference
    {
        return SdmkReference::query()->where('type', $jenis->value)
            ->where(fn ($q) => $q->whereRaw('UPPER(code) = ?', [$kode])
                ->orWhere(fn ($w) => $w->whereNull('code')->whereRaw("UPPER(REPLACE(value, '_', '-')) = ?", [$kode])))
            ->when($abaikanId, fn ($q) => $q->whereKeyNot($abaikanId))->first();
    }

    private function kodeOtomatis(T $jenis, string $nama): string
    {
        $dasar = trim(substr(preg_replace('/[^A-Z0-9]+/', '-', strtoupper(Str::ascii($nama))) ?? '', 0, 26), '-');
        $dasar = strlen($dasar) >= 2 ? $dasar : ($jenis === T::Divisi ? 'DIV' : 'JAB').'-'.($dasar ?: 'BARU');
        $kode = $dasar;
        for ($n = 2; $this->cariKode($jenis, $kode); $n++) {
            $kode = "{$dasar}-{$n}";
        }

        return $kode;
    }

    private function valueBaru(T $jenis, string $kode): string
    {
        $dasar = strtolower(str_replace('-', '_', $kode));
        $value = $dasar;
        for ($n = 2; SdmkReference::query()->where('type', $jenis->value)->where('value', $value)->exists(); $n++) {
            $value = "{$dasar}_{$n}";
        }

        return $value;
    }

    private function divisiImpor(string $kode, string $nama): ?SdmkReference
    {
        if ($kode !== '' && ($d = $this->cariKode(T::Divisi, strtoupper($kode)))) {
            return $d;
        }

        return $nama !== '' ? SdmkReference::query()->where('type', T::Divisi->value)->whereRaw('LOWER(label) = ?', [mb_strtolower($nama)])->first() : null;
    }

    private function idDivisi(?string $value): ?int
    {
        return $value ? SdmkReference::query()->where('type', T::Divisi->value)->where('value', $value)->value('id') : null;
    }
}
