<?php

namespace App\Services\Diagnosis;

use App\Enums\Diagnosis\StatusMapping;
use App\Models\Icd10Code;
use App\Services\AuditLogService;
use App\Support\Terminology\Icd10;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MasterDiagnosisService
{
    private const CARI = ['LOWER(kode) LIKE ?', 'LOWER(nama) LIKE ?', 'LOWER(definisi) LIKE ?'];

    private const URUT = ['kode' => 'kode', 'diagnosis' => 'nama', 'diperbarui' => 'updated_at'];

    public const RELATIONS = ['updater', 'validator'];

    /** @param array{q?: string, status?: ?string, terminologi?: ?string, mapping?: ?string, urut?: string, arah?: string} $f */
    public function query(array $f): Builder
    {
        $term = $f['q'] ?? '';
        $arah = ($f['arah'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $kolom = self::URUT[$f['urut'] ?? 'kode'] ?? 'kode';

        return Icd10Code::query()
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(function (Builder $w) use ($like) {
                    foreach (self::CARI as $sql) {
                        $w->orWhereRaw($sql, [$like]);
                    }
                });
            })
            ->when($f['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->when($f['terminologi'] ?? null, fn (Builder $q, string $t) => $q->where('terminologi', $t))
            ->when($f['mapping'] ?? null, fn (Builder $q, string $m) => $q->where('mapping_status', $m))
            ->orderBy($kolom, $arah)
            ->when($kolom !== 'kode', fn (Builder $q) => $q->orderBy('kode'));
    }

    public function list(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->query($filters)->withPunyaSubkode()->with(self::RELATIONS)
            ->paginate($perPage, ['*'], 'page', $page);
    }

    public function muat(int $id): Icd10Code
    {
        return Icd10Code::query()->withPunyaSubkode()->with(self::RELATIONS)->findOrFail($id);
    }

    /** @param array<string, mixed> $data  hasil validasi SaveDiagnosisRequest */
    public function simpan(?Icd10Code $kode, array $data, ?int $userId): Icd10Code
    {
        $baru = $kode === null;
        if ($baru) {
            $ada = Icd10Code::query()->where('terminologi', $data['terminologi'])
                ->where('versi', $data['versi'])->where('kode', $data['kode'])->exists();
            if ($ada) {
                throw ValidationException::withMessages(['kode' => 'Kode ini sudah ada untuk terminologi & versi yang sama.']);
            }
            $kode = new Icd10Code([
                'kode' => $data['kode'],
                'terminologi' => $data['terminologi'],
                'versi' => $data['versi'],
                'sumber' => 'Input manual Master Klinis; VERSION='.$data['versi'],
                'created_by' => $userId,
            ]);
        }

        $kode->nama = trim($data['diagnosis']);
        $kode->definisi = filled($data['definisi'] ?? null) ? trim($data['definisi']) : null;
        if (isset($data['status']) || $baru) {
            $kode->is_active = ($data['status'] ?? 'aktif') === 'aktif';
        }

        if (isset($data['mappingStatus'])) {
            $this->terapkanMapping($kode, StatusMapping::from($data['mappingStatus']), $userId);
        } elseif (! $baru && $kode->isDirty('nama')) {
            // Display berubah: validasi lama tidak berlaku lagi.
            $this->terapkanMapping($kode, StatusMapping::BelumDipetakan, $userId);
        }

        $perubahan = $baru ? null : $this->perubahan($kode);
        $kode->updated_by = $userId;
        $kode->save();

        AuditLogService::record($userId, $baru ? 'diagnosis.icd10.create' : 'diagnosis.icd10.update',
            $baru ? 'Diagnosis ICD-10 ditambahkan' : 'Diagnosis ICD-10 diubah', null,
            ['id' => $kode->id, 'kode' => $kode->kode, 'perubahan' => $perubahan]);

        return $this->muat($kode->id);
    }

    public function ubahStatus(Icd10Code $kode, bool $aktif, ?int $userId): Icd10Code
    {
        if ($kode->is_active !== $aktif) {
            $kode->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
            AuditLogService::record($userId, 'diagnosis.icd10.status', 'Status diagnosis ICD-10 diubah', null,
                ['id' => $kode->id, 'kode' => $kode->kode, 'aktif' => $aktif]);
        }

        return $this->muat($kode->id);
    }

    public function ubahMapping(Icd10Code $kode, StatusMapping $status, ?int $userId): Icd10Code
    {
        if ($kode->mapping_status !== $status) {
            $this->terapkanMapping($kode, $status, $userId);
            $kode->updated_by = $userId;
            $kode->save();
            AuditLogService::record($userId, 'diagnosis.icd10.mapping', 'Validasi mapping diagnosis ICD-10 diubah', null,
                ['id' => $kode->id, 'kode' => $kode->kode, 'mappingStatus' => $status->value]);
        }

        return $this->muat($kode->id);
    }

    /**
     * Upsert per (terminologi, versi, kode). Baris tidak valid dilewati dan dilaporkan.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{dibuat: int, diperbarui: int, tidakBerubah: int, gagal: list<array{baris: int, kode: string, pesan: string}>}
     */
    public function impor(array $rows, ?int $userId): array
    {
        $gagal = [];
        $valid = [];
        foreach ($rows as $i => $r) {
            $baris = (int) ($r['baris'] ?? $i + 1);
            $kode = Icd10::normalize($r['kode'] ?? '');
            $terminologi = trim((string) ($r['terminologi'] ?? '')) ?: Icd10::TERMINOLOGI_WHO;
            $versi = trim((string) ($r['versi'] ?? '')) ?: Icd10::VERSI_DEFAULT;
            $nama = trim((string) ($r['diagnosis'] ?? ''));
            $definisi = trim((string) ($r['definisi'] ?? ''));
            $status = mb_strtolower(trim((string) ($r['status'] ?? '')));

            $pesan = match (true) {
                ! Icd10::isValid($kode) => 'Format kode ICD-10 tidak valid.',
                ! in_array($terminologi, Icd10::TERMINOLOGI, true) => 'Terminologi harus '.implode(' / ', Icd10::TERMINOLOGI).'.',
                preg_match(Icd10::POLA_VERSI, $versi) !== 1 => 'Versi tidak valid.',
                $nama === '' => 'Nama diagnosis kosong.',
                mb_strlen($nama) > 255 => 'Nama diagnosis lebih dari 255 karakter.',
                mb_strlen($definisi) > 2000 => 'Definisi lebih dari 2000 karakter.',
                ! in_array($status, ['', 'aktif', 'nonaktif'], true) => 'Status harus aktif atau nonaktif.',
                default => null,
            };
            if ($pesan) {
                $gagal[] = ['baris' => $baris, 'kode' => mb_substr((string) ($r['kode'] ?? ''), 0, 20), 'pesan' => $pesan];

                continue;
            }

            // Baris duplikat dalam satu file: baris terakhir yang dipakai.
            $valid["$terminologi|$versi|$kode"] = compact('kode', 'terminologi', 'versi', 'nama', 'definisi', 'status');
        }

        $hasil = ['dibuat' => 0, 'diperbarui' => 0, 'tidakBerubah' => 0];
        DB::transaction(function () use ($valid, $userId, &$hasil) {
            $ada = Icd10Code::query()->whereIn('kode', array_unique(array_column($valid, 'kode')))->get()
                ->keyBy(fn (Icd10Code $c) => "$c->terminologi|$c->versi|$c->kode");
            $baru = [];
            $now = now();

            foreach ($valid as $key => $v) {
                $c = $ada->get($key);
                if (! $c) {
                    $baru[] = [
                        'kode' => $v['kode'], 'terminologi' => $v['terminologi'], 'versi' => $v['versi'],
                        'nama' => $v['nama'], 'definisi' => $v['definisi'] ?: null,
                        'sumber' => 'Impor workbook ICD-10; VERSION='.$v['versi'],
                        'is_active' => $v['status'] !== 'nonaktif',
                        'mapping_status' => StatusMapping::BelumDipetakan->value,
                        'created_by' => $userId, 'updated_by' => $userId,
                        'created_at' => $now, 'updated_at' => $now,
                    ];

                    continue;
                }

                $c->nama = $v['nama'];
                if ($v['definisi'] !== '') {
                    $c->definisi = $v['definisi'];
                }
                if ($v['status'] !== '') {
                    $c->is_active = $v['status'] === 'aktif';
                }
                if ($c->isDirty('nama')) {
                    $this->terapkanMapping($c, StatusMapping::BelumDipetakan, $userId);
                }
                if ($c->isDirty()) {
                    $c->updated_by = $userId;
                    $c->save();
                    $hasil['diperbarui']++;
                } else {
                    $hasil['tidakBerubah']++;
                }
            }

            foreach (array_chunk($baru, 500) as $chunk) {
                Icd10Code::query()->insert($chunk);
            }
            $hasil['dibuat'] = count($baru);
        });

        AuditLogService::record($userId, 'diagnosis.icd10.import', 'Impor master diagnosis ICD-10', null,
            [...$hasil, 'gagal' => count($gagal)]);

        return [...$hasil, 'gagal' => $gagal];
    }

    private function terapkanMapping(Icd10Code $c, StatusMapping $status, ?int $userId): void
    {
        $c->mapping_status = $status;
        $tervalidasi = $status === StatusMapping::TervalidasiLokal;
        $c->mapping_divalidasi_at = $tervalidasi ? now() : null;
        $c->mapping_divalidasi_by = $tervalidasi ? $userId : null;
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    private function perubahan(Icd10Code $c): array
    {
        $out = [];
        foreach (['nama', 'definisi', 'is_active', 'mapping_status'] as $f) {
            if ($c->isDirty($f)) {
                $lama = $c->getOriginal($f);
                $out[$f] = [$lama instanceof \BackedEnum ? $lama->value : $lama, $c->getAttributes()[$f] ?? null];
            }
        }

        return $out;
    }
}
