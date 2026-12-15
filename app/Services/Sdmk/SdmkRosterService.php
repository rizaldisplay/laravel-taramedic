<?php

namespace App\Services\Sdmk;

use App\Actions\Masterdata\Sdmk\GenerateSdmkCodeAction;
use App\Enums\SdmkReferenceType as T;
use App\Enums\StatusIzin;
use App\Enums\StatusSdmk;
use App\Events\SdmkActivityRecorded;
use App\Exceptions\SdmkAlreadyExistsException;
use App\Models\Facility;
use App\Models\HealthWorker;
use App\Models\Poli;
use App\Models\SdmkReference;
use App\Models\WorkerPlacement;
use App\Services\AuditLogService;
use App\Support\SdmkFiles;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Roster "Data SDMK" (Manajemen Klinik): daftar berfilter, pendaftaran ringkas (draf),
 * penanda data uji, hapus permanen yang aman, pemeriksaan berkas, dan ekspor CSV.
 *
 * Status STR/SIP roster (dihitung, tidak disimpan):
 *  - Kedaluwarsa        : STR lewat masa berlaku, atau punya SIP tetapi tidak ada yang efektif (sama dengan stats()).
 *  - Segera berakhir    : license_status = Akan Berakhir.
 *  - Valid              : license_status = Aktif.
 *  - Menunggu verifikasi: sisanya (izin belum lengkap/belum diverifikasi).
 */
final class SdmkRosterService
{
    public const SIP_VALID = 'Valid';

    public const SIP_MENUNGGU = 'Menunggu verifikasi';

    public const SIP_SEGERA = 'Segera berakhir';

    public const SIP_KEDALUWARSA = 'Kedaluwarsa';

    public const STATUS_SIP = [self::SIP_VALID, self::SIP_MENUNGGU, self::SIP_SEGERA, self::SIP_KEDALUWARSA];

    /** Kolom identitas yang boleh kosong pada SDMK draf (lihat HealthWorker::identitasLengkap()). */
    private const KOLOM_DRAF = ['tanggal_lahir', 'nomor_hp', 'alamat_lengkap', 'village_code', 'nama_kontak_darurat', 'nomor_hp_kontak_darurat'];

    /** Kata penanda data uji pada nama (dicocokkan per kata, bukan potongan kata: "Fujiati" tidak cocok). */
    private const KATA_UJI = ['test', 'testing', 'tes', 'uji', 'coba', 'dummy', 'contoh', 'sample'];

    public const KOLOM_EKSPOR = [
        'kode_sdmk', 'nik', 'nama_lengkap', 'gelar_depan', 'gelar_belakang', 'jenis_kelamin', 'jenis_sdmk', 'profesi',
        'kompetensi_utama', 'nomor_str', 'status_str_sip', 'jumlah_sip', 'unit_poli', 'fasyankes', 'status', 'nomor_ihs',
        'identitas_lengkap', 'data_uji',
    ];

    public function __construct(private readonly GenerateSdmkCodeAction $generateCode) {}

    // ------------------------------------------------------------------ daftar

    /** @param array<string, mixed> $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return $this->query($f)
            ->orderBy('nama_lengkap')->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @param array<string, mixed> $f search, status, profesi, kompetensi, poliId, statusSip, kelengkapan, dataUji */
    public function query(array $f): Builder
    {
        $today = $this->today();

        return HealthWorker::query()
            ->with(['placements' => fn ($q) => $q->where('status', 'Aktif')->with(['facility:id,name', 'poli:id,name'])])
            ->withCount([
                'sips',
                'sips as sips_efektif_count' => fn ($q) => $q->where('status', '!=', 'Tidak Aktif')->whereDate('berlaku_hingga', '>=', $today),
            ])
            ->when($f['search'] ?? null, fn (Builder $q, $s) => $this->cari($q, $s))
            ->when(($f['status'] ?? null) && StatusSdmk::tryFrom($f['status']), fn (Builder $q) => $q->where('status', $f['status']))
            ->when($f['profesi'] ?? null, fn (Builder $q, $v) => $q->where('profesi', $v))
            ->when($f['kompetensi'] ?? null, fn (Builder $q, $v) => $q->where('kompetensi_utama', $v))
            ->when($f['poliId'] ?? null, fn (Builder $q, $id) => $q->whereHas('placements', fn ($p) => $p->where('status', 'Aktif')->where('poli_id', $id)))
            ->when($f['statusSip'] ?? null, fn (Builder $q, $s) => $this->filterStatusSip($q, $s, $today))
            ->when(($f['kelengkapan'] ?? null) === 'draf', fn (Builder $q) => $this->whereDraf($q))
            ->when(($f['kelengkapan'] ?? null) === 'lengkap', fn (Builder $q) => $q->where(function (Builder $w) {
                foreach (self::KOLOM_DRAF as $k) {
                    $w->whereNotNull($k);
                }
            }))
            ->when(isset($f['dataUji']) && $f['dataUji'] !== null, fn (Builder $q) => $q->where('is_test_data', (bool) $f['dataUji']));
    }

    /** Nama, kode, STR, nomor IHS, nomor SIP; NIK hanya bila 16 digit persis (tidak dicari dengan LIKE). */
    private function cari(Builder $q, string $term): void
    {
        $like = '%'.addcslashes($term, '%_\\').'%';

        $q->where(function (Builder $w) use ($term, $like) {
            $w->search($term)
                ->orWhere('ihs_number', 'like', $like)
                ->orWhereHas('sips', fn ($s) => $s->where('nomor_sip', 'like', $like));
        });
    }

    public function statusSip(HealthWorker $w): string
    {
        $strLewat = $w->str_expires_at && $w->str_expires_at->toDateString() < $this->today();
        $sipHabis = (int) $w->sips_count > 0 && (int) $w->sips_efektif_count === 0;

        if ($strLewat || $sipHabis) {
            return self::SIP_KEDALUWARSA;
        }

        return match ($w->license_status) {
            StatusIzin::Aktif => self::SIP_VALID,
            StatusIzin::AkanBerakhir => self::SIP_SEGERA,
            default => self::SIP_MENUNGGU,
        };
    }

    private function filterStatusSip(Builder $q, string $status, string $today): void
    {
        $kedaluwarsa = function (Builder $w) use ($today) {
            // whereNotNull: tanpa ini NOT(NULL < hari ini) = NULL dan SDMK tanpa tanggal STR ikut terbuang.
            $w->where(fn (Builder $x) => $x->whereNotNull('str_expires_at')->whereDate('str_expires_at', '<', $today))
                ->orWhere(fn (Builder $x) => $x->whereHas('sips')
                    ->whereDoesntHave('sips', fn ($s) => $s->where('status', '!=', 'Tidak Aktif')->whereDate('berlaku_hingga', '>=', $today)));
        };

        if ($status === self::SIP_KEDALUWARSA) {
            $q->where($kedaluwarsa);

            return;
        }

        $q->whereNot($kedaluwarsa);
        match ($status) {
            self::SIP_VALID => $q->where('license_status', StatusIzin::Aktif->value),
            self::SIP_SEGERA => $q->where('license_status', StatusIzin::AkanBerakhir->value),
            default => $q->whereNotIn('license_status', [StatusIzin::Aktif->value, StatusIzin::AkanBerakhir->value]),
        };
    }

    private function whereDraf(Builder $q): void
    {
        $q->where(function (Builder $w) {
            foreach (self::KOLOM_DRAF as $k) {
                $w->orWhereNull($k);
            }
        });
    }

    public function jumlahDraf(): int
    {
        return HealthWorker::query()->where(fn (Builder $q) => $this->whereDraf($q))->count();
    }

    /** Pilihan filter roster: profesi & kompetensi dari referensi aktif, unit = poli aktif. */
    public function opsiFilter(): array
    {
        $refs = SdmkReference::query()->where('is_active', true)
            ->whereIn('type', [T::Profesi->value, T::KompetensiUtama->value])
            ->orderBy('sort')->orderBy('label')->get()->groupBy('type');
        $map = fn (string $t) => ($refs->get($t) ?? collect())->map(fn ($r) => ['value' => $r->value, 'label' => $r->label])->values();

        return [
            'profesi' => $map(T::Profesi->value),
            'kompetensi' => $map(T::KompetensiUtama->value),
            'unit' => Poli::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn ($p) => ['value' => (string) $p->id, 'label' => $p->name])->values(),
            'status' => collect(StatusSdmk::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->value])->values(),
            'statusSip' => collect(self::STATUS_SIP)->map(fn ($s) => ['value' => $s, 'label' => $s])->values(),
        ];
    }

    /** @return array{profesi: array<string, string>, kompetensi: array<string, string>} label referensi per nilai */
    public function labelReferensi(): array
    {
        $refs = SdmkReference::query()->whereIn('type', [T::Profesi->value, T::KompetensiUtama->value])->get(['type', 'value', 'label']);

        return [
            'profesi' => $refs->where('type', T::Profesi->value)->pluck('label', 'value')->all(),
            'kompetensi' => $refs->where('type', T::KompetensiUtama->value)->pluck('label', 'value')->all(),
        ];
    }

    // ------------------------------------------------------------------ pendaftaran ringkas (draf)

    /** @param array<string, mixed> $v hasil RingkasSdmkRequest::ringkas() */
    public function daftarkan(array $v, ?int $userId): HealthWorker
    {
        if (HealthWorker::withTrashed()->where('nik', $v['nik'])->exists()) {
            throw new SdmkAlreadyExistsException;
        }

        $poli = $this->poli($v['poliId'] ?? null);
        $facilityId = $poli ? $this->fasilitasUntuk($poli) : null;

        try {
            $worker = DB::transaction(function () use ($v, $poli, $facilityId, $userId) {
                $worker = HealthWorker::create([
                    ...$this->nama($v['nama']),
                    'nik' => $v['nik'],
                    'jenis_kelamin' => $v['jenisKelamin'],
                    'kewarganegaraan' => 'WNI',
                    'jenis_sdmk' => $v['jenisSdmk'],
                    'profesi' => $v['profesi'],
                    'kompetensi_utama' => $v['kompetensi'] ?? null,
                    'str_number' => $v['nomorStr'] ?? null,
                    'status' => StatusSdmk::Aktif,
                    'sdmk_code' => $this->generateCode->execute(),
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);

                if ($poli) {
                    $this->tempatkan($worker, $poli, $facilityId);
                }

                return $worker;
            });
        } catch (UniqueConstraintViolationException) {
            throw new SdmkAlreadyExistsException;
        }

        SdmkActivityRecorded::dispatch($worker->id, 'riwayat', 'SDMK ditambahkan (data belum lengkap)', $worker->sdmk_code, $userId);
        AuditLogService::record($userId, 'sdmk.create', 'Pendaftaran ringkas SDMK', null, ['health_worker_id' => $worker->id, 'sdmk_code' => $worker->sdmk_code]);

        return $worker;
    }

    /** @param array<string, mixed> $v hasil RingkasSdmkRequest::ringkas() (nama, profesi, unit, status) */
    public function ubah(HealthWorker $worker, array $v, ?int $userId): HealthWorker
    {
        $poli = array_key_exists('poliId', $v) ? $this->poli($v['poliId']) : null;
        $facilityId = $poli ? $this->fasilitasUntuk($poli) : null;

        DB::transaction(function () use ($worker, $v, $poli, $facilityId, $userId) {
            $worker->fill([
                ...$this->nama($v['nama']),
                'jenis_sdmk' => $v['jenisSdmk'],
                'profesi' => $v['profesi'],
                'status' => $v['status'],
                'updated_by' => $userId,
            ])->save();

            if ($poli) {
                $aktif = $worker->placements()->where('status', 'Aktif')->first();
                if ($aktif) {
                    if ((int) $aktif->poli_id !== $poli->id) {
                        $aktif->update(['poli_id' => $poli->id, 'facility_id' => $facilityId, 'service_location_id' => null]);
                    }
                } else {
                    $this->tempatkan($worker, $poli, $facilityId);
                }
            }
        });

        SdmkActivityRecorded::dispatch($worker->id, 'riwayat', 'Data SDMK diubah dari roster', $worker->sdmk_code, $userId);
        AuditLogService::record($userId, 'sdmk.update', 'Ubah data SDMK dari roster', null, ['health_worker_id' => $worker->id, 'sdmk_code' => $worker->sdmk_code]);

        return $worker;
    }

    private function poli(mixed $id): ?Poli
    {
        return $id ? Poli::query()->where('is_active', true)->find($id) : null;
    }

    private function fasilitasUntuk(Poli $poli): int
    {
        $id = $poli->facility_id ?: Facility::query()->where('is_active', true)->orderBy('id')->value('id');
        if (! $id) {
            throw ValidationException::withMessages(['unit' => 'Belum ada fasyankes aktif untuk penempatan unit ini.']);
        }

        return (int) $id;
    }

    private function tempatkan(HealthWorker $worker, Poli $poli, int $facilityId): void
    {
        WorkerPlacement::create([
            'health_worker_id' => $worker->id,
            'facility_id' => $facilityId,
            'poli_id' => $poli->id,
            'peran' => 'pelaksana',
            'status' => 'Aktif',
            'tanggal_mulai' => $this->today(),
        ]);
    }

    /**
     * "dr. Andi Wijaya, Sp.PD" -> gelar depan "dr.", nama "Andi Wijaya", gelar belakang "Sp.PD".
     *
     * @return array{nama_lengkap: string, gelar_depan: ?string, gelar_belakang: ?string}
     */
    public function nama(string $input): array
    {
        $input = trim(preg_replace('/\s+/', ' ', $input));
        [$depanNama, $belakang] = array_pad(explode(',', $input, 2), 2, null);

        $depan = null;
        if (preg_match('/^((?:(?:prof|dr|drg|apt|ns|bdn|ners)\.\s*)+)(.+)$/i', trim($depanNama), $m)) {
            $depan = trim($m[1]);
            $depanNama = $m[2];
        }

        return [
            'nama_lengkap' => trim($depanNama),
            'gelar_depan' => $depan ?: null,
            'gelar_belakang' => $belakang !== null && trim($belakang) !== '' ? mb_substr(trim($belakang), 0, 60) : null,
        ];
    }

    // ------------------------------------------------------------------ data uji

    /** Kandidat data uji yang belum ditandai: NIK diawali 9999 atau nama memuat kata uji. Tanpa NIK di respons. */
    public function kandidatDataUji(): Collection
    {
        $pola = collect(self::KATA_UJI)->map(fn ($k) => preg_quote($k, '/'))->implode('|');

        return HealthWorker::query()
            ->where('is_test_data', false)
            ->where(function (Builder $q) {
                $q->where('nik', 'like', '9999%');
                foreach (self::KATA_UJI as $k) {
                    $q->orWhereRaw('LOWER(nama_lengkap) LIKE ?', ['%'.$k.'%']);
                }
            })
            ->orderBy('nama_lengkap')
            ->limit(500)
            ->get()
            ->map(function (HealthWorker $w) use ($pola) {
                $nik = str_starts_with((string) $w->nik, '9999');
                $nama = (bool) preg_match('/(^|[^\pL])('.$pola.')($|[^\pL])/iu', $w->nama_lengkap);

                return ($nik || $nama) ? [
                    'id' => $w->id,
                    'kodeSdmk' => $w->sdmk_code,
                    'nama' => $w->displayName(),
                    'alasan' => $nik ? 'NIK diawali 9999' : 'Nama memuat kata uji',
                ] : null;
            })
            ->filter()->values();
    }

    /** @param list<int> $ids */
    public function tandaiDataUji(array $ids, bool $tandai, ?int $userId): int
    {
        $n = HealthWorker::query()->whereIn('id', $ids)->where('is_test_data', ! $tandai)->update(['is_test_data' => $tandai, 'updated_by' => $userId]);

        AuditLogService::record($userId, $tandai ? 'sdmk.test_data.mark' : 'sdmk.test_data.unmark',
            ($tandai ? 'Tandai' : 'Hapus penanda').' data uji SDMK', null, ['ids' => array_values($ids), 'diubah' => $n]);

        return $n;
    }

    // ------------------------------------------------------------------ hapus permanen

    /**
     * Hapus permanen hanya SDMK Tidak Aktif yang tidak terhubung Master Dokter dan tidak punya penempatan.
     * Lainnya dilewati beserta alasannya. Berkas pribadi ikut dihapus dari disk.
     *
     * @param  list<int>  $ids
     * @return array{dihapus: int, dilewati: list<array{id: int, kodeSdmk: string, nama: string, alasan: string}>}
     */
    public function hapusTidakAktif(array $ids, ?int $userId): array
    {
        $workers = HealthWorker::query()->with(['competencies:id,health_worker_id,document_path', 'sips:id,health_worker_id,document_path'])
            ->withCount('placements')->whereIn('id', $ids)->get();
        $berDokter = DB::table('doctors')->whereIn('health_worker_id', $workers->pluck('id'))->pluck('health_worker_id')->flip();

        $dilewati = [];
        $dihapus = [];
        foreach ($workers as $w) {
            $alasan = match (true) {
                $w->status !== StatusSdmk::TidakAktif => 'Status masih '.$w->status->value,
                $berDokter->has($w->id) => 'Terhubung dengan Master Dokter',
                $w->placements_count > 0 => 'Masih punya riwayat penempatan unit',
                default => null,
            };
            if ($alasan) {
                $dilewati[] = ['id' => $w->id, 'kodeSdmk' => $w->sdmk_code, 'nama' => $w->displayName(), 'alasan' => $alasan];

                continue;
            }

            $berkas = array_filter([$w->foto_path, ...$w->competencies->pluck('document_path'), ...$w->sips->pluck('document_path')]);
            DB::transaction(fn () => $w->forceDelete());
            foreach ($berkas as $path) {
                SdmkFiles::delete($path);
            }
            $dihapus[] = ['id' => $w->id, 'sdmk_code' => $w->sdmk_code];
        }

        if ($dihapus) {
            AuditLogService::record($userId, 'sdmk.force_delete', 'Hapus permanen SDMK tidak aktif', null, ['dihapus' => $dihapus, 'dilewati' => count($dilewati)]);
        }

        return ['dihapus' => count($dihapus), 'dilewati' => $dilewati];
    }

    // ------------------------------------------------------------------ berkas

    /**
     * Periksa apakah berkas SDMK (foto, SIP, sertifikat kompetensi) masih ada di disk.
     *
     * @param  list<int>  $ids
     * @return array{diperiksa: int, hilang: list<array{id: int, kodeSdmk: string, nama: string, berkas: list<string>}>}
     */
    public function periksaBerkas(array $ids): array
    {
        $disk = Storage::disk(config('sdmk.disk'));
        $workers = HealthWorker::query()->with(['competencies:id,health_worker_id,nama,document_path', 'sips:id,health_worker_id,nomor_sip,document_path'])
            ->whereIn('id', $ids)->get();

        $hilang = [];
        foreach ($workers as $w) {
            $daftar = [];
            if ($w->foto_path && ! $disk->exists($w->foto_path)) {
                $daftar[] = 'Foto';
            }
            foreach ($w->sips as $s) {
                if ($s->document_path && ! $disk->exists($s->document_path)) {
                    $daftar[] = 'Dokumen SIP '.$s->nomor_sip;
                }
            }
            foreach ($w->competencies as $c) {
                if ($c->document_path && ! $disk->exists($c->document_path)) {
                    $daftar[] = 'Sertifikat '.$c->nama;
                }
            }
            if ($daftar) {
                $hilang[] = ['id' => $w->id, 'kodeSdmk' => $w->sdmk_code, 'nama' => $w->displayName(), 'berkas' => $daftar];
            }
        }

        return ['diperiksa' => $workers->count(), 'hilang' => $hilang];
    }

    // ------------------------------------------------------------------ ekspor

    /** @param array<string, mixed> $f filter daftar */
    public function ekspor(array $f, ?int $userId): StreamedResponse
    {
        $label = $this->labelReferensi();
        $aman = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
        $query = $this->query($f)->orderBy('nama_lengkap')->orderBy('id');

        AuditLogService::record($userId, 'sdmk.export', 'Ekspor roster SDMK (berisi NIK)', null, ['filter' => array_filter($f, fn ($v) => $v !== null && $v !== '' && ! is_array($v))]);

        return response()->streamDownload(function () use ($query, $label, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::KOLOM_EKSPOR);
            $query->chunk(500, function ($rows) use ($out, $label, $aman) {
                foreach ($rows as $w) {
                    $p = $w->placements->first();
                    fputcsv($out, array_map($aman, [
                        $w->sdmk_code, $w->nik, $w->nama_lengkap, $w->gelar_depan ?? '', $w->gelar_belakang ?? '',
                        $w->jenis_kelamin?->value ?? '', $w->jenis_sdmk ?? '', $label['profesi'][$w->profesi] ?? ($w->profesi ?? ''),
                        $label['kompetensi'][$w->kompetensi_utama] ?? ($w->kompetensi_utama ?? ''), $w->str_number ?? '',
                        $this->statusSip($w), (string) $w->sips_count, $p?->poli?->name ?? '', $p?->facility?->name ?? '',
                        $w->status->value, $w->ihs_number ?? '', $w->identitasLengkap() ? 'ya' : 'tidak', $w->is_test_data ? 'ya' : 'tidak',
                    ]));
                }
            });
            fclose($out);
        }, 'roster-sdmk-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function today(): string
    {
        return now(config('sdmk.timezone'))->toDateString();
    }
}
