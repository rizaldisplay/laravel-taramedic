<?php

namespace App\Services\Tindakan;

use App\Enums\Tarif\Penjamin;
use App\Enums\Tindakan\KategoriTindakan;
use App\Enums\Tindakan\StatusMappingTindakan;
use App\Models\Poli;
use App\Models\Procedure;
use App\Models\ProcedureHistory;
use App\Models\ProcedureTariff;
use App\Models\SdmkReference;
use App\Services\AuditLogService;
use App\Support\Tarif\RiwayatTarif;
use App\Support\Terminology\Icd9cm;
use App\Support\Terminology\Snomed;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class MasterTindakanService
{
    private const CARI = [
        'LOWER(kode) LIKE ?', 'LOWER(nama) LIKE ?', 'LOWER(icd9cm_code) LIKE ?', 'LOWER(icd9cm_display) LIKE ?',
        'LOWER(kptl_code) LIKE ?', 'LOWER(snomed_code) LIKE ?',
    ];

    public const RELATIONS = ['poli', 'tarifAktif', 'updater'];

    public const PREFIX_KODE = 'TND-';

    public const POLA_KODE = '/^[A-Z0-9][A-Z0-9.\-_]{0,29}$/';

    /** @param array{q?: string, kategori?: ?string, status?: ?string, mapping?: ?string, scope?: ?string, urut?: string, arah?: string} $f */
    public function query(array $f): Builder
    {
        $term = $f['q'] ?? '';
        $arah = ($f['arah'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
        $kolom = ['kode' => 'kode', 'nama' => 'nama', 'kategori' => 'kategori', 'tarifUmum' => 'tarif_umum_urut'][$f['urut'] ?? 'kode'] ?? 'kode';
        $scope = $f['scope'] ?? null;

        return Procedure::query()->withTarifUmum()
            ->when($term !== '', function (Builder $q) use ($term) {
                $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
                $q->where(function (Builder $w) use ($like) {
                    foreach (self::CARI as $sql) {
                        $w->orWhereRaw($sql, [$like]);
                    }
                });
            })
            ->when($f['kategori'] ?? null, fn (Builder $q, string $k) => $q->where('kategori', $k))
            ->when($f['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->when($f['mapping'] ?? null, fn (Builder $q, string $m) => $q->where('mapping_status', $m))
            ->when($scope === 'semua', fn (Builder $q) => $q->whereNull('poli_id'))
            ->when($scope && $scope !== 'semua', fn (Builder $q) => $q->where('poli_id', (int) $scope))
            ->orderBy($kolom, $arah)
            ->when($kolom !== 'kode', fn (Builder $q) => $q->orderBy('kode'));
    }

    public function list(array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->query($filters)->with(self::RELATIONS)->paginate($perPage, ['*'], 'page', $page);
    }

    public function muat(int $id): Procedure
    {
        return Procedure::query()->withTarifUmum()->with(self::RELATIONS)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    public function opsi(): array
    {
        return [
            'kategori' => collect(KategoriTindakan::cases())->map(fn (KategoriTindakan $k) => [
                'value' => $k->value, 'label' => $k->label(), 'snomed' => $k->snomed()[0], 'snomedDisplay' => $k->snomed()[1],
            ])->values(),
            'poli' => Poli::query()->where('is_active', true)->orderBy('name')->get(['id', 'kode', 'name'])
                ->map(fn (Poli $p) => ['id' => $p->id, 'kode' => $p->kode, 'nama' => $p->name])->values(),
            'profesi' => $this->profesi()->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
            'kodeBerikutnya' => $this->kodeBerikutnya(),
        ];
    }

    /** @return Collection<string, string> value => label */
    public function profesi(): Collection
    {
        return SdmkReference::query()->where('type', 'profesi')->where('is_active', true)
            ->orderBy('sort')->pluck('label', 'value');
    }

    /** Label profesi, dihitung sekali per request (dipakai tiap baris resource). @return array<string, string> */
    public function profesiLabel(): array
    {
        $attr = request()->attributes;
        if (! $attr->has('tindakan.profesi')) {
            $attr->set('tindakan.profesi', $this->profesi()->all());
        }

        return $attr->get('tindakan.profesi');
    }

    public function kodeBerikutnya(): string
    {
        $maks = Procedure::query()->where('kode', 'like', self::PREFIX_KODE.'%')->pluck('kode')
            ->map(fn (string $k) => (int) preg_replace('/\D/', '', substr($k, strlen(self::PREFIX_KODE))))
            ->max() ?? 0;

        return self::PREFIX_KODE.str_pad((string) ($maks + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $v  hasil SaveTindakanRequest::toAttributes()
     */
    public function simpan(?Procedure $p, array $v, ?int $userId, string $sumber = 'Input manual Master Tindakan'): Procedure
    {
        return DB::transaction(function () use ($p, $v, $userId, $sumber) {
            $baru = $p === null;
            if ($baru) {
                $kode = ! empty($v['kode']) ? $v['kode'] : $this->kodeBerikutnya();
                if (Procedure::query()->where('kode', $kode)->exists()) {
                    throw ValidationException::withMessages(['kode' => 'Kode tindakan sudah dipakai.']);
                }
                $p = new Procedure(['kode' => $kode, 'sumber' => $sumber, 'created_by' => $userId]);
            }

            $p->fill(array_intersect_key($v, array_flip([
                'nama', 'kategori', 'ringkasan', 'poli_id', 'profesi', 'icd9cm_code', 'icd9cm_versi', 'icd9cm_display',
                'kptl_code', 'snomed_code', 'snomed_display', 'billable', 'butuh_bmhp',
            ])));
            if (array_key_exists('aktif', $v) && $v['aktif'] !== null) {
                $p->is_active = (bool) $v['aktif'];
            }

            $kodeBerubah = $p->isDirty(['icd9cm_code', 'snomed_code', 'icd9cm_display', 'snomed_display']);
            if (! empty($v['mapping_status'])) {
                $p->mapping_status = $v['mapping_status'];
            } elseif ($baru) {
                $p->mapping_status = $p->icd9cm_code ? StatusMappingTindakan::PerluReview : StatusMappingTindakan::BelumDipetakan;
            } elseif ($kodeBerubah) {
                // Kode/display berubah: validasi lama gugur.
                $p->mapping_status = StatusMappingTindakan::PerluReview;
            }

            $diubah = $baru ? [] : array_keys($p->getDirty());
            if ($baru || $diubah) {
                $p->updated_by = $userId;
                $p->save();
            }

            $catatan = [];
            foreach ([Penjamin::Umum, Penjamin::Bpjs] as $j) {
                $key = 'tarif_'.$j->value;
                if (array_key_exists($key, $v)) {
                    $c = $this->setTarif($p, $j, $v[$key], $userId);
                    if ($c) {
                        $catatan[] = $c;
                    }
                }
            }

            if ($baru) {
                $this->catat($p, "Tindakan dibuat ({$p->sumber}).", $userId);
            } elseif ($diubah) {
                $this->catat($p, 'Diperbarui: '.implode(', ', array_map([$this, 'labelKolom'], $diubah)).'.', $userId);
            }
            foreach ($catatan as $c) {
                $this->catat($p, $c, $userId);
            }

            if ($baru || $diubah || $catatan) {
                AuditLogService::record($userId, $baru ? 'tindakan.create' : 'tindakan.update',
                    $baru ? 'Master tindakan ditambahkan' : 'Master tindakan diubah', null,
                    ['id' => $p->id, 'kode' => $p->kode, 'kolom' => $diubah, 'tarif' => $catatan]);
            }

            return $this->muat($p->id);
        });
    }

    public function ubahStatus(Procedure $p, bool $aktif, ?int $userId): Procedure
    {
        if ($p->is_active !== $aktif) {
            DB::transaction(function () use ($p, $aktif, $userId) {
                $p->forceFill(['is_active' => $aktif, 'updated_by' => $userId])->save();
                $this->catat($p, 'Status tindakan diubah menjadi '.($aktif ? 'Aktif' : 'Nonaktif').'.', $userId);
                AuditLogService::record($userId, 'tindakan.status', 'Status master tindakan diubah', null,
                    ['id' => $p->id, 'kode' => $p->kode, 'aktif' => $aktif]);
            });
        }

        return $this->muat($p->id);
    }

    /** @return Collection<int, ProcedureHistory> */
    public function riwayat(Procedure $p): Collection
    {
        return $p->riwayat()->with('user')->limit(100)->get();
    }

    /** @return Collection<int, ProcedureTariff> */
    public function riwayatTarif(Procedure $p): Collection
    {
        return $p->tarif()->orderByDesc('berlaku_mulai')->orderByDesc('id')->limit(50)->get();
    }

    /**
     * Impor per baris (upsert berdasar kode). Baris gagal dilaporkan, baris lain tetap tersimpan.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{dibuat: int, diperbarui: int, tidakBerubah: int, gagal: list<array{baris: int, kode: string, pesan: string}>}
     */
    public function impor(array $rows, ?int $userId): array
    {
        $poli = Poli::query()->get(['id', 'kode', 'name']);
        $profesi = $this->profesi();
        $hasil = ['dibuat' => 0, 'diperbarui' => 0, 'tidakBerubah' => 0, 'gagal' => []];

        foreach ($rows as $i => $r) {
            $baris = (int) ($r['baris'] ?? $i + 1);
            $kode = strtoupper(trim((string) ($r['kode'] ?? '')));
            try {
                if ($kode !== '' && preg_match(self::POLA_KODE, $kode) !== 1) {
                    throw ValidationException::withMessages(['kode' => 'Kode hanya boleh huruf, angka, titik, strip (maks. 30).']);
                }
                $v = $this->barisImpor($r, $poli, $profesi);
                $ada = $kode !== '' ? Procedure::query()->where('kode', $kode)->first() : null;
                if (! $ada) {
                    if (empty($v['nama'])) {
                        throw ValidationException::withMessages(['nama' => 'Nama tindakan kosong.']);
                    }
                    $v['kategori'] ??= KategoriTindakan::TindakanMedis->value;
                }
                $jumlahRiwayat = $ada ? $ada->riwayat()->count() : 0;
                $p = $this->simpan($ada, [...$v, 'kode' => $kode ?: null], $userId, 'Impor CSV Master Tindakan');
                if (! $ada) {
                    $hasil['dibuat']++;
                } elseif ($p->riwayat()->count() > $jumlahRiwayat) {
                    $hasil['diperbarui']++;
                } else {
                    $hasil['tidakBerubah']++;
                }
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $baris, 'kode' => mb_substr($kode, 0, 30), 'pesan' => collect($e->errors())->flatten()->first()];
            }
        }

        AuditLogService::record($userId, 'tindakan.import', 'Impor master tindakan', null,
            [...$hasil, 'gagal' => count($hasil['gagal'])]);

        return $hasil;
    }

    /** @return array<string, mixed> */
    private function barisImpor(array $r, Collection $poli, Collection $profesi): array
    {
        $teks = fn (string $k) => trim((string) ($r[$k] ?? ''));
        $gagal = fn (string $pesan) => throw ValidationException::withMessages(['baris' => $pesan]);
        $v = [];

        if ($teks('nama') !== '') {
            mb_strlen($teks('nama')) <= 255 || $gagal('Nama tindakan lebih dari 255 karakter.');
            $v['nama'] = $teks('nama');
        }
        if ($teks('kategori') !== '') {
            $k = KategoriTindakan::dariTeks($teks('kategori')) ?? $gagal('Kategori tidak dikenal: '.$teks('kategori').'.');
            $v['kategori'] = $k->value;
        }
        if ($teks('unitScope') !== '') {
            $s = mb_strtolower($teks('unitScope'));
            if (in_array($s, ['semua unit', 'semua-unit', 'semua'], true)) {
                $v['poli_id'] = null;
            } else {
                $cocok = $poli->first(fn (Poli $p) => mb_strtolower((string) $p->kode) === $s || mb_strtolower($p->name) === $s);
                $v['poli_id'] = $cocok?->id ?? $gagal('Unit/poli tidak ditemukan: '.$teks('unitScope').'.');
            }
        }
        if ($teks('icd9cm') !== '') {
            $c = Icd9cm::normalize($teks('icd9cm'));
            Icd9cm::isValid($c) || $gagal('Format ICD-9-CM tidak valid.');
            $v['icd9cm_code'] = $c;
        }
        if ($teks('icd9cmDisplay') !== '') {
            $v['icd9cm_display'] = mb_substr($teks('icd9cmDisplay'), 0, 255);
        }
        if ($teks('kptl') !== '') {
            $v['kptl_code'] = mb_substr($teks('kptl'), 0, 30);
        }
        if ($teks('snomed') !== '') {
            Snomed::isConceptId($teks('snomed')) || $gagal('Kode SNOMED CT tidak valid.');
            $v['snomed_code'] = $teks('snomed');
        }
        if ($teks('ringkasan') !== '') {
            $v['ringkasan'] = mb_substr($teks('ringkasan'), 0, 2000);
        }
        if ($teks('profesi') !== '') {
            $v['profesi'] = collect(preg_split('/[;|]/', $teks('profesi')))->map(fn ($x) => trim($x))->filter()
                ->map(fn ($x) => $profesi->has($x) ? $x : ($profesi->search(fn ($l) => mb_strtolower($l) === mb_strtolower($x)) ?: $gagal("Profesi tidak dikenal: $x.")))
                ->unique()->values()->all();
        }
        foreach (['tarifUmum' => 'tarif_umum', 'tarifBpjs' => 'tarif_bpjs'] as $k => $kolom) {
            if ($teks($k) !== '') {
                $n = preg_replace('/[^\d]/', '', $teks($k));
                $n !== '' || $gagal('Tarif harus berupa angka.');
                $v[$kolom] = (float) $n;
            }
        }
        if ($teks('status') !== '') {
            $s = mb_strtolower($teks('status'));
            in_array($s, ['aktif', 'nonaktif'], true) || $gagal('Status harus aktif atau nonaktif.');
            $v['aktif'] = $s === 'aktif';
        }

        return $v;
    }

    private function setTarif(Procedure $p, Penjamin $j, mixed $nominal, ?int $userId): ?string
    {
        $catatan = RiwayatTarif::set(ProcedureTariff::class, 'procedure_id', $p->id, $j, $nominal, $userId);
        $p->unsetRelation('tarifAktif');

        return $catatan;
    }

    private function catat(Procedure $p, string $aktivitas, ?int $userId): void
    {
        ProcedureHistory::query()->create(['procedure_id' => $p->id, 'aktivitas' => mb_substr($aktivitas, 0, 500), 'user_id' => $userId]);
    }

    private function labelKolom(string $kolom): string
    {
        return [
            'nama' => 'nama', 'kategori' => 'kategori', 'ringkasan' => 'ringkasan', 'poli_id' => 'unit/scope',
            'profesi' => 'profesi', 'icd9cm_code' => 'ICD-9-CM', 'icd9cm_versi' => 'versi ICD-9-CM',
            'icd9cm_display' => 'nama ICD-9-CM', 'kptl_code' => 'KPTL', 'snomed_code' => 'SNOMED CT',
            'snomed_display' => 'display SNOMED CT', 'mapping_status' => 'status mapping', 'billable' => 'penagihan',
            'butuh_bmhp' => 'kebutuhan BMHP', 'is_active' => 'status',
        ][$kolom] ?? $kolom;
    }
}
