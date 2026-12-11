<?php

namespace App\Services\Laboratorium;

use App\Enums\Laboratorium\JenisHasilLab;
use App\Enums\Laboratorium\StatusPemetaanLoinc;
use App\Models\LabCategory;
use App\Models\LabPackage;
use App\Models\LabSpecimen;
use App\Models\LabTest;
use App\Services\AuditLogService;
use App\Support\Terminology\Loinc;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MasterLaboratoriumService
{
    /** Literal (tanpa input pengguna). */
    private const CARI = ['LOWER(lab_tests.kode) LIKE ?', 'LOWER(lab_tests.nama) LIKE ?', 'LOWER(lab_tests.loinc_code) LIKE ?'];

    public const RELATIONS = ['kategori', 'spesimen', 'rujukan', 'updater'];

    /** Kode: huruf besar/angka dengan - _ . (spasi diubah jadi -). */
    public const POLA_KODE = '/^[A-Z0-9][A-Z0-9._\-]{0,39}$/';

    public static function normalKode(?string $kode): string
    {
        return strtoupper((string) preg_replace('/\s+/', '-', trim((string) $kode)));
    }

    // ------------------------------------------------------------------ ringkasan & opsi

    /** @return array{pemeriksaanAktif: int, paketPemeriksaan: int, pemetaanPerluDitinjau: int} */
    public function ringkasan(): array
    {
        return [
            'pemeriksaanAktif' => LabTest::query()->where('is_active', true)->count(),
            'paketPemeriksaan' => LabPackage::query()->where('is_active', true)->count(),
            'pemetaanPerluDitinjau' => LabTest::query()->where('is_active', true)
                ->where('loinc_status', StatusPemetaanLoinc::PerluDitinjau->value)->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function opsi(): array
    {
        $ref = fn (Model $m) => ['id' => $m->id, 'kode' => $m->kode, 'nama' => $m->nama, 'aktif' => $m->is_active];

        return [
            'kategori' => LabCategory::query()->orderBy('urutan')->orderBy('nama')->get()->map($ref)->values(),
            'spesimen' => LabSpecimen::query()->orderBy('nama')->get()->map($ref)->values(),
            'jenisHasil' => collect(JenisHasilLab::cases())->map(fn (JenisHasilLab $j) => ['value' => $j->value, 'label' => $j->label()])->values(),
            // Untuk pemilih komponen paket.
            'pemeriksaan' => LabTest::query()->where('is_active', true)->orderBy('kode')->limit(2000)
                ->get(['id', 'kode', 'nama'])->map(fn (LabTest $t) => ['id' => $t->id, 'kode' => $t->kode, 'nama' => $t->nama])->values(),
        ];
    }

    // ------------------------------------------------------------------ item pemeriksaan

    /** @param array{q?: string, status?: ?string, kategori?: ?int, loinc?: ?string, tampil?: ?bool} $f */
    public function query(array $f): Builder
    {
        $term = $f['q'] ?? '';

        return LabTest::query()
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(function (Builder $w) use ($like) {
                    foreach (self::CARI as $sql) {
                        $w->orWhereRaw($sql, [$like]);
                    }
                    $w->orWhereHas('kategori', fn (Builder $k) => $k->whereRaw('LOWER(nama) LIKE ?', [$like]))
                        ->orWhereHas('spesimen', fn (Builder $s) => $s->whereRaw('LOWER(nama) LIKE ?', [$like]));
                });
            })
            ->when($f['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->when($f['kategori'] ?? null, fn (Builder $q, int $id) => $q->where('lab_category_id', $id))
            ->when($f['loinc'] ?? null, fn (Builder $q, string $s) => $q->where('loinc_status', $s))
            ->when(isset($f['tampil']), fn (Builder $q) => $q->where('tampil_permintaan', (bool) $f['tampil']))
            ->orderBy('kode');
    }

    public function list(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->query($filters)->with(self::RELATIONS)->paginate($perPage, ['*'], 'page', $page);
    }

    public function muat(int $id): LabTest
    {
        return LabTest::query()->with(self::RELATIONS)->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $v  kolom model (hanya yang dikirim) + opsional `aktif`
     */
    public function simpan(?LabTest $t, array $v, ?int $userId, string $sumber = 'input manual'): LabTest
    {
        return DB::transaction(function () use ($t, $v, $userId, $sumber) {
            $baru = $t === null;
            if ($baru) {
                if (LabTest::query()->where('kode', $v['kode'])->exists()) {
                    throw ValidationException::withMessages(['kode' => 'Kode pemeriksaan sudah dipakai.']);
                }
                $t = new LabTest(['kode' => $v['kode'], 'created_by' => $userId, 'loinc_status' => StatusPemetaanLoinc::PerluDitinjau]);
            }

            $t->fill(array_intersect_key($v, array_flip([
                'nama', 'deskripsi', 'lab_category_id', 'lab_specimen_id', 'jenis_hasil', 'metode',
                'waktu_menit', 'tampil_permintaan', 'satuan', 'loinc_code', 'loinc_display',
            ])));
            if (array_key_exists('aktif', $v) && $v['aktif'] !== null) {
                $t->is_active = (bool) $v['aktif'];
            }

            // Kode/display LOINC berubah tanpa status eksplisit → perlu ditinjau ulang.
            if (! $baru && $t->isDirty(['loinc_code', 'loinc_display']) && ! array_key_exists('loinc_status', $v)) {
                $this->setStatusLoinc($t, StatusPemetaanLoinc::PerluDitinjau, $userId);
            }
            if (array_key_exists('loinc_status', $v) && $v['loinc_status'] !== null) {
                $this->setStatusLoinc($t, StatusPemetaanLoinc::from($v['loinc_status']), $userId);
            }

            $diubah = $baru ? [] : array_keys($t->getDirty());
            if ($baru || $diubah) {
                $t->updated_by = $userId;
                $t->save();
                AuditLogService::record($userId, $baru ? 'lab.pemeriksaan.create' : 'lab.pemeriksaan.update',
                    $baru ? "Item pemeriksaan lab ditambahkan ({$sumber})" : "Item pemeriksaan lab diubah ({$sumber})", null,
                    ['id' => $t->id, 'kode' => $t->kode, 'kolom' => $diubah]);
            }

            return $this->muat($t->id);
        });
    }

    public function ubahStatus(LabTest $t, bool $aktif, ?int $userId): LabTest
    {
        if ($t->is_active !== $aktif) {
            $t->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
            AuditLogService::record($userId, 'lab.pemeriksaan.status', 'Status item pemeriksaan lab diubah', null,
                ['id' => $t->id, 'kode' => $t->kode, 'aktif' => $aktif]);
        }

        return $this->muat($t->id);
    }

    public function ubahStatusLoinc(LabTest $t, StatusPemetaanLoinc $status, ?int $userId): LabTest
    {
        if ($t->loinc_status !== $status) {
            $this->setStatusLoinc($t, $status, $userId);
            $t->updated_by = $userId;
            $t->save();
            AuditLogService::record($userId, 'lab.pemeriksaan.loinc', 'Status pemetaan LOINC diubah', null,
                ['id' => $t->id, 'kode' => $t->kode, 'loinc' => $t->loinc_code, 'status' => $status->value]);
        }

        return $this->muat($t->id);
    }

    /**
     * Ganti seluruh rentang rujukan item (urutan = urutan kiriman).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function simpanRujukan(LabTest $t, array $rows, ?int $userId): LabTest
    {
        DB::transaction(function () use ($t, $rows, $userId) {
            $t->rujukan()->delete();
            foreach (array_values($rows) as $i => $r) {
                $t->rujukan()->create([
                    'kelompok' => $r['kelompok'], 'nilai_normal' => $r['nilaiNormal'],
                    'batas_bawah' => $r['batasBawah'] ?? null, 'batas_atas' => $r['batasAtas'] ?? null,
                    'satuan' => $r['satuan'] ?? null, 'nilai_kritis' => $r['nilaiKritis'] ?? null, 'urutan' => $i,
                ]);
            }
            $t->forceFill(['updated_by' => $userId])->touch();
            AuditLogService::record($userId, 'lab.pemeriksaan.rujukan', 'Rentang rujukan lab diubah', null,
                ['id' => $t->id, 'kode' => $t->kode, 'jumlah' => count($rows)]);
        });

        return $this->muat($t->id);
    }

    /**
     * Upsert per kode; sel kosong tidak menimpa data lama. Baris gagal dilaporkan.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{dibuat: int, diperbarui: int, tidakBerubah: int, gagal: list<array{baris: int, kode: string, pesan: string}>}
     */
    public function impor(array $rows, ?int $userId): array
    {
        $hasil = ['dibuat' => 0, 'diperbarui' => 0, 'tidakBerubah' => 0, 'gagal' => []];
        $cari = function (string $model, string $teks) {
            $t = mb_strtolower($teks);

            return $model::query()->whereRaw('LOWER(kode) = ?', [$t])->orWhereRaw('LOWER(nama) = ?', [$t])->first();
        };

        foreach ($rows as $i => $r) {
            $baris = (int) ($r['baris'] ?? $i + 1);
            $kode = self::normalKode($r['kode'] ?? '');
            try {
                $teks = fn (string $k) => trim((string) ($r[$k] ?? ''));
                $gagal = fn (string $m) => throw ValidationException::withMessages(['baris' => $m]);

                preg_match(self::POLA_KODE, $kode) === 1 || $gagal('Kode kosong atau tidak valid (huruf, angka, - _ ., maks. 40).');
                $ada = LabTest::query()->where('kode', $kode)->first();
                $v = ['kode' => $kode];

                if ($teks('nama') !== '') {
                    mb_strlen($teks('nama')) <= 200 || $gagal('Nama pemeriksaan lebih dari 200 karakter.');
                    $v['nama'] = $teks('nama');
                } elseif (! $ada) {
                    $gagal('Nama pemeriksaan kosong.');
                }
                foreach (['kategori' => [LabCategory::class, 'lab_category_id', 'Kategori'], 'spesimen' => [LabSpecimen::class, 'lab_specimen_id', 'Spesimen']] as $k => [$model, $kolom, $label]) {
                    if ($teks($k) !== '') {
                        $m = $cari($model, $teks($k)) ?? $gagal("{$label} \"{$teks($k)}\" tidak ditemukan di master.");
                        $v[$kolom] = $m->id;
                    } elseif (! $ada) {
                        $gagal("{$label} wajib diisi untuk item baru.");
                    }
                }
                if ($teks('jenisHasil') !== '') {
                    $v['jenis_hasil'] = (JenisHasilLab::dariTeks($teks('jenisHasil')) ?? $gagal('Jenis hasil harus numerik, teks, atau kualitatif.'))->value;
                } elseif (! $ada) {
                    $v['jenis_hasil'] = JenisHasilLab::Numerik->value;
                }
                if ($teks('metode') !== '') {
                    $v['metode'] = mb_substr($teks('metode'), 0, 150);
                }
                if ($teks('waktuMenit') !== '') {
                    ctype_digit($teks('waktuMenit')) && (int) $teks('waktuMenit') <= 10080 || $gagal('Waktu (menit) harus angka 0–10080.');
                    $v['waktu_menit'] = (int) $teks('waktuMenit');
                }
                if ($teks('permintaanDokter') !== '') {
                    $p = mb_strtolower($teks('permintaanDokter'));
                    in_array($p, ['tampil', 'sembunyi', 'ya', 'tidak', '1', '0'], true) || $gagal('Permintaan dokter harus Tampil atau Sembunyi.');
                    $v['tampil_permintaan'] = in_array($p, ['tampil', 'ya', '1'], true);
                }
                if ($teks('status') !== '') {
                    $st = mb_strtolower($teks('status'));
                    in_array($st, ['aktif', 'nonaktif'], true) || $gagal('Status harus aktif atau nonaktif.');
                    $v['aktif'] = $st === 'aktif';
                }
                if ($teks('loinc') !== '') {
                    Loinc::isValid($teks('loinc')) || $gagal('Kode LOINC tidak valid (cek digit terakhir).');
                    $v['loinc_code'] = $teks('loinc');
                }
                if ($teks('loincDisplay') !== '') {
                    $v['loinc_display'] = mb_substr($teks('loincDisplay'), 0, 255);
                }
                if ($teks('satuan') !== '') {
                    mb_strlen($teks('satuan')) <= 30 || $gagal('Satuan lebih dari 30 karakter.');
                    $v['satuan'] = $teks('satuan');
                }

                $this->simpan($ada, $v, $userId, 'impor CSV');
                if (! $ada) {
                    $hasil['dibuat']++;
                } elseif ($ada->wasChanged()) {
                    $hasil['diperbarui']++;
                } else {
                    $hasil['tidakBerubah']++;
                }
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $baris, 'kode' => mb_substr($kode, 0, 40), 'pesan' => collect($e->errors())->flatten()->first()];
            }
        }

        AuditLogService::record($userId, 'lab.pemeriksaan.import', 'Impor item pemeriksaan lab', null, [...$hasil, 'gagal' => count($hasil['gagal'])]);

        return $hasil;
    }

    // ------------------------------------------------------------------ kategori, spesimen, paket

    /** @return Collection<int, LabCategory> */
    public function daftarKategori(): Collection
    {
        return LabCategory::query()->withCount('pemeriksaan')->orderBy('urutan')->orderBy('nama')->get();
    }

    /** @return Collection<int, LabSpecimen> */
    public function daftarSpesimen(): Collection
    {
        return LabSpecimen::query()->withCount('pemeriksaan')->orderBy('nama')->get();
    }

    /** @return Collection<int, LabPackage> */
    public function daftarPaket(): Collection
    {
        return LabPackage::query()->with('pemeriksaan:id,kode,nama,is_active')->orderBy('kode')->get();
    }

    /**
     * Simpan kategori/spesimen. $jenis dipakai untuk pesan & audit.
     *
     * @template T of LabCategory|LabSpecimen
     *
     * @param  class-string<T>  $model
     * @param  T|null  $m
     * @param  array<string, mixed>  $v
     * @return T
     */
    public function simpanReferensi(string $model, ?Model $m, array $v, ?int $userId, string $jenis): Model
    {
        return DB::transaction(function () use ($model, $m, $v, $userId, $jenis) {
            $baru = $m === null;
            if ($baru) {
                if ($model::query()->where('kode', $v['kode'])->exists()) {
                    throw ValidationException::withMessages(['kode' => "Kode {$jenis} sudah dipakai."]);
                }
                $m = new $model(['kode' => $v['kode'], 'created_by' => $userId]);
            }
            unset($v['kode']);
            if (array_key_exists('aktif', $v)) {
                $m->is_active = (bool) $v['aktif'];
                unset($v['aktif']);
            }
            $m->fill($v);
            if ($baru || $m->isDirty()) {
                $kolom = array_keys($m->getDirty());
                $m->updated_by = $userId;
                $m->save();
                AuditLogService::record($userId, "lab.{$jenis}.".($baru ? 'create' : 'update'), "Master {$jenis} lab ".($baru ? 'ditambahkan' : 'diubah'), null,
                    ['id' => $m->id, 'kode' => $m->kode, 'kolom' => $baru ? [] : $kolom]);
            }

            return $m->fresh()->loadCount('pemeriksaan');
        });
    }

    /** @param array<string, mixed> $v (kolom + `pemeriksaan` = list id item, + `aktif`) */
    public function simpanPaket(?LabPackage $p, array $v, ?int $userId): LabPackage
    {
        return DB::transaction(function () use ($p, $v, $userId) {
            $baru = $p === null;
            if ($baru) {
                if (LabPackage::query()->where('kode', $v['kode'])->exists()) {
                    throw ValidationException::withMessages(['kode' => 'Kode paket sudah dipakai.']);
                }
                $p = new LabPackage(['kode' => $v['kode'], 'created_by' => $userId]);
            }
            $p->fill(array_intersect_key($v, array_flip(['nama', 'deskripsi', 'estimasi_menit'])));
            if (array_key_exists('aktif', $v)) {
                $p->is_active = (bool) $v['aktif'];
            }
            $p->updated_by = $userId;
            $p->save();

            if (array_key_exists('pemeriksaan', $v)) {
                $ids = array_values(array_unique(array_map('intval', $v['pemeriksaan'])));
                $p->pemeriksaan()->sync(collect($ids)->mapWithKeys(fn (int $id, int $i) => [$id => ['urutan' => $i]])->all());
            }
            AuditLogService::record($userId, $baru ? 'lab.paket.create' : 'lab.paket.update', $baru ? 'Paket lab ditambahkan' : 'Paket lab diubah', null,
                ['id' => $p->id, 'kode' => $p->kode, 'item' => $p->pemeriksaan()->pluck('kode')->all()]);

            return $p->fresh()->load('pemeriksaan:id,kode,nama,is_active');
        });
    }

    public function ubahStatusReferensi(Model $m, bool $aktif, ?int $userId, string $jenis): Model
    {
        if ($m->is_active !== $aktif) {
            $m->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
            AuditLogService::record($userId, "lab.{$jenis}.status", "Status {$jenis} lab diubah", null,
                ['id' => $m->id, 'kode' => $m->kode, 'aktif' => $aktif]);
        }

        return $m;
    }

    private function setStatusLoinc(LabTest $t, StatusPemetaanLoinc $s, ?int $userId): void
    {
        if ($s === StatusPemetaanLoinc::TerpetakanLokal && ! Loinc::isValid($t->loinc_code)) {
            throw ValidationException::withMessages(['loincStatus' => 'Isi kode LOINC yang valid sebelum memvalidasi pemetaan.']);
        }
        $t->loinc_status = $s;
        $t->loinc_divalidasi_at = $s === StatusPemetaanLoinc::TerpetakanLokal ? now() : null;
        $t->loinc_divalidasi_by = $s === StatusPemetaanLoinc::TerpetakanLokal ? $userId : null;
    }
}
