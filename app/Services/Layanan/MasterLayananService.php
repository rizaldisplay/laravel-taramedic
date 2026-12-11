<?php

namespace App\Services\Layanan;

use App\Enums\Tarif\Penjamin;
use App\Models\ClinicService;
use App\Models\ClinicServiceHistory;
use App\Models\ClinicServiceTariff;
use App\Services\AuditLogService;
use App\Support\Tarif\RiwayatTarif;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MasterLayananService
{
    private const CARI = ['LOWER(kode) LIKE ?', 'LOWER(nama) LIKE ?', 'LOWER(deskripsi) LIKE ?'];

    public const RELATIONS = ['tarifAktif', 'updater'];

    /** Kode: huruf besar/angka dengan - _ . (spasi diubah jadi -). */
    public const POLA_KODE = '/^[A-Z0-9][A-Z0-9._\-]{0,39}$/';

    /** kolom payload => penjamin */
    public const KOLOM_TARIF = ['tarif_umum' => Penjamin::Umum, 'tarif_bpjs' => Penjamin::Bpjs, 'tarif_asuransi' => Penjamin::Asuransi];

    public static function normalKode(?string $kode): string
    {
        return strtoupper((string) preg_replace('/\s+/', '-', trim((string) $kode)));
    }

    /** @param array{q?: string, status?: ?string, urut?: string, arah?: string} $f */
    public function query(array $f): Builder
    {
        $term = $f['q'] ?? '';
        $arah = ($f['arah'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $kolom = ['kode' => 'kode', 'nama' => 'nama', 'tarifUmum' => 'tarif_umum_urut', 'status' => 'is_active'][$f['urut'] ?? 'kode'] ?? 'kode';

        return ClinicService::query()->withTarifUmum()
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(function (Builder $w) use ($like) {
                    foreach (self::CARI as $sql) {
                        $w->orWhereRaw($sql, [$like]);
                    }
                });
            })
            ->when($f['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->orderBy($kolom, $arah)
            ->when($kolom !== 'kode', fn (Builder $q) => $q->orderBy('kode'));
    }

    public function list(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->query($filters)->with(self::RELATIONS)->paginate($perPage, ['*'], 'page', $page);
    }

    public function muat(int $id): ClinicService
    {
        return ClinicService::query()->withTarifUmum()->with(self::RELATIONS)->findOrFail($id);
    }

    /** @param array<string, mixed> $v kolom model + tarif_* + aktif (hanya yang dikirim) */
    public function simpan(?ClinicService $s, array $v, ?int $userId, string $sumber = 'input manual'): ClinicService
    {
        return DB::transaction(function () use ($s, $v, $userId, $sumber) {
            $baru = $s === null;
            if ($baru) {
                if (ClinicService::query()->where('kode', $v['kode'])->exists()) {
                    throw ValidationException::withMessages(['kode' => 'Kode layanan sudah dipakai.']);
                }
                $s = new ClinicService(['kode' => $v['kode'], 'created_by' => $userId]);
            }

            $s->fill(array_intersect_key($v, array_flip(['nama', 'deskripsi'])));
            if (array_key_exists('aktif', $v) && $v['aktif'] !== null) {
                $s->is_active = (bool) $v['aktif'];
            }
            $diubah = $baru ? [] : array_keys($s->getDirty());
            if ($baru || $diubah) {
                $s->updated_by = $userId;
                $s->save();
            }

            $catatan = [];
            foreach (self::KOLOM_TARIF as $kolom => $j) {
                if (array_key_exists($kolom, $v)) {
                    $c = RiwayatTarif::set(ClinicServiceTariff::class, 'clinic_service_id', $s->id, $j, $v[$kolom], $userId);
                    if ($c) {
                        $catatan[] = $c;
                    }
                }
            }

            if ($baru) {
                $this->catat($s, "Layanan dibuat ({$sumber}).", $userId);
            } elseif ($diubah) {
                $label = ['nama' => 'nama', 'deskripsi' => 'deskripsi', 'is_active' => 'status'];
                $this->catat($s, 'Diperbarui: '.implode(', ', array_map(fn ($k) => $label[$k] ?? $k, $diubah)).'.', $userId);
            }
            foreach ($catatan as $c) {
                $this->catat($s, $c, $userId);
            }
            if ($baru || $diubah || $catatan) {
                AuditLogService::record($userId, $baru ? 'layanan.create' : 'layanan.update',
                    $baru ? 'Master layanan ditambahkan' : 'Master layanan diubah', null,
                    ['id' => $s->id, 'kode' => $s->kode, 'kolom' => $diubah, 'tarif' => $catatan]);
            }

            return $this->muat($s->id);
        });
    }

    public function ubahStatus(ClinicService $s, bool $aktif, ?int $userId): ClinicService
    {
        if ($s->is_active !== $aktif) {
            DB::transaction(function () use ($s, $aktif, $userId) {
                $s->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
                $this->catat($s, 'Status layanan diubah menjadi '.($aktif ? 'Aktif' : 'Nonaktif').'.', $userId);
                AuditLogService::record($userId, 'layanan.status', 'Status master layanan diubah', null,
                    ['id' => $s->id, 'kode' => $s->kode, 'aktif' => $aktif]);
            });
        }

        return $this->muat($s->id);
    }

    /** @return Collection<int, ClinicServiceHistory> */
    public function riwayat(ClinicService $s): Collection
    {
        return $s->riwayat()->with('user')->limit(100)->get();
    }

    /** @return Collection<int, ClinicServiceTariff> */
    public function riwayatTarif(ClinicService $s): Collection
    {
        return $s->tarif()->orderByDesc('berlaku_mulai')->orderByDesc('id')->limit(50)->get();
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

        foreach ($rows as $i => $r) {
            $baris = (int) ($r['baris'] ?? $i + 1);
            $kode = self::normalKode($r['kode'] ?? '');
            try {
                $teks = fn (string $k) => trim((string) ($r[$k] ?? ''));
                $gagal = fn (string $m) => throw ValidationException::withMessages(['baris' => $m]);

                preg_match(self::POLA_KODE, $kode) === 1 || $gagal('Kode kosong atau tidak valid (huruf, angka, - _ ., maks. 40).');
                $ada = ClinicService::query()->where('kode', $kode)->first();
                $v = ['kode' => $kode];
                if ($teks('nama') !== '') {
                    mb_strlen($teks('nama')) <= 150 || $gagal('Nama layanan lebih dari 150 karakter.');
                    $v['nama'] = $teks('nama');
                } elseif (! $ada) {
                    $gagal('Nama layanan kosong.');
                }
                if ($teks('deskripsi') !== '') {
                    $v['deskripsi'] = mb_substr($teks('deskripsi'), 0, 2000);
                }
                foreach (['tarifUmum' => 'tarif_umum', 'tarifBpjs' => 'tarif_bpjs', 'tarifAsuransi' => 'tarif_asuransi'] as $k => $kolom) {
                    if ($teks($k) !== '') {
                        $n = preg_replace('/[^\d]/', '', $teks($k));
                        $n !== '' || $gagal('Tarif harus berupa angka.');
                        $v[$kolom] = (float) $n;
                    }
                }
                if (! $ada && ! array_key_exists('tarif_umum', $v)) {
                    $gagal('Tarif umum wajib diisi untuk layanan baru.');
                }
                if ($teks('status') !== '') {
                    $st = mb_strtolower($teks('status'));
                    in_array($st, ['aktif', 'nonaktif'], true) || $gagal('Status harus aktif atau nonaktif.');
                    $v['aktif'] = $st === 'aktif';
                }

                $sebelum = $ada ? $ada->riwayat()->count() : 0;
                $s = $this->simpan($ada, $v, $userId, 'impor CSV');
                if (! $ada) {
                    $hasil['dibuat']++;
                } elseif ($s->riwayat()->count() > $sebelum) {
                    $hasil['diperbarui']++;
                } else {
                    $hasil['tidakBerubah']++;
                }
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $baris, 'kode' => mb_substr($kode, 0, 40), 'pesan' => collect($e->errors())->flatten()->first()];
            }
        }

        AuditLogService::record($userId, 'layanan.import', 'Impor master layanan', null, [...$hasil, 'gagal' => count($hasil['gagal'])]);

        return $hasil;
    }

    private function catat(ClinicService $s, string $aktivitas, ?int $userId): void
    {
        ClinicServiceHistory::query()->create(['clinic_service_id' => $s->id, 'aktivitas' => mb_substr($aktivitas, 0, 500), 'user_id' => $userId]);
    }
}
