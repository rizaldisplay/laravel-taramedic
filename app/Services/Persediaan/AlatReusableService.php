<?php

namespace App\Services\Persediaan;

use App\Enums\Masterdata\Lokasi\TipeLokasi;
use App\Enums\Persediaan\JenisEventAlat;
use App\Enums\Persediaan\StatusAlat;
use App\Models\MedicalAsset;
use App\Models\ServiceLocation;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Sequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Persediaan > Alat Reusable: register MedicalAsset terpisah dari stok (tidak menyentuh stock_ledger).
 * - Registrasi mencatat event `registrasi`; kode otomatis AST-0001 bila kosong. Kode & nomor seri unik tanpa peka huruf.
 * - Lokasi & status hanya berubah lewat event lifecycle (riwayat utuh); mutasi lokasi wajib berpindah lokasi, perubahan
 *   status wajib berganti status. Event kalibrasi boleh menetapkan jadwal kalibrasi berikutnya.
 * - Ubah data identitas (kode, nama, seri, merk, catatan, jadwal kalibrasi) dicatat sebagai event `ubah_data`.
 * - Tidak ada hapus: alat yang tidak dipakai lagi berstatus rusak/nonaktif.
 */
final class AlatReusableService
{
    /** Batas hari "kalibrasi segera". */
    public const HARI_KALIBRASI_SEGERA = 30;

    /** @param  array{search: ?string, status: ?string, kalibrasi: ?string}  $f */
    public function list(array $f, int $page, int $perPage): LengthAwarePaginator
    {
        return MedicalAsset::query()->withCount('events')
            ->when($f['search'], fn ($q, $s) => $q->search($s))
            ->when($f['status'], fn ($q, $s) => $q->where('status', $s))
            ->when($f['kalibrasi'] === 'jatuh_tempo', fn ($q) => $q->where('status', '<>', StatusAlat::Rusak->value)
                ->whereNotNull('kalibrasi_berikutnya')
                ->whereDate('kalibrasi_berikutnya', '<=', today()->addDays(self::HARI_KALIBRASI_SEGERA)))
            ->orderBy('nama')->orderBy('kode')
            ->paginate($perPage, ['*'], 'page', $page);
    }

    /** @return array<string, int> */
    public function ringkasan(): array
    {
        $per = MedicalAsset::query()->selectRaw('status, COUNT(*) as jumlah')->groupBy('status')->pluck('jumlah', 'status');
        $hasil = ['total' => (int) $per->sum()];
        foreach (StatusAlat::cases() as $s) {
            $hasil[$s->value] = (int) ($per[$s->value] ?? 0);
        }
        $aktif = MedicalAsset::query()->where('status', '<>', StatusAlat::Rusak->value)->whereNotNull('kalibrasi_berikutnya');
        $hasil['kalibrasiJatuhTempo'] = (clone $aktif)->whereDate('kalibrasi_berikutnya', '<=', today()->addDays(self::HARI_KALIBRASI_SEGERA))->count();
        $hasil['kalibrasiLewat'] = (clone $aktif)->whereDate('kalibrasi_berikutnya', '<', today())->count();

        return $hasil;
    }

    /** Saran lokasi: ruang/area aktif di Lokasi Pelayanan + lokasi yang sudah dipakai alat. @return list<string> */
    public function opsiLokasi(): array
    {
        $master = ServiceLocation::query()->where('is_active', true)
            ->whereIn('tipe', [TipeLokasi::Ruang->value, TipeLokasi::AreaLainnya->value])->pluck('name');
        $dipakai = MedicalAsset::query()->distinct()->pluck('lokasi');

        return $master->merge($dipakai)->filter()->unique(fn ($l) => mb_strtolower($l))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /** @param  array<string, mixed>  $data  kode?, nama, nomor_seri?, merk_model?, lokasi, kalibrasi_berikutnya?, status, catatan? */
    public function create(array $data, User $user): MedicalAsset
    {
        return DB::transaction(function () use ($data, $user) {
            $kode = $data['kode'] ?? null;
            if ($kode === null) {
                do {
                    $kode = sprintf('AST-%04d', Sequence::next('alat_reusable'));
                } while (MedicalAsset::query()->whereRaw('LOWER(kode) = ?', [mb_strtolower($kode)])->exists());
            }
            $this->periksaUnik($kode, $data['nomor_seri'] ?? null, null);

            $alat = MedicalAsset::create([
                'kode' => $kode,
                'nama' => $data['nama'],
                'nomor_seri' => $data['nomor_seri'] ?? null,
                'merk_model' => $data['merk_model'] ?? null,
                'lokasi' => $data['lokasi'],
                'kalibrasi_berikutnya' => $data['kalibrasi_berikutnya'] ?? null,
                'status' => $data['status'],
                'catatan' => $data['catatan'] ?? null,
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);
            $alat->events()->create([
                'jenis' => JenisEventAlat::Registrasi, 'keterangan' => $data['catatan'] ?? 'Registrasi unit alat reusable ke sistem.',
                'lokasi' => $alat->lokasi, 'status' => $alat->status, 'kalibrasi_berikutnya' => $alat->kalibrasi_berikutnya, 'user_id' => $user->id,
            ]);
            AuditLogService::record($user->id, 'medical_asset.create', "Alat reusable {$alat->kode} {$alat->nama} didaftarkan.", null, ['id' => $alat->id]);

            return $alat;
        });
    }

    /** Ubah identitas alat (bukan lokasi/status). @param  array<string, mixed>  $data */
    public function update(MedicalAsset $alat, array $data, User $user): MedicalAsset
    {
        return DB::transaction(function () use ($alat, $data, $user) {
            $alat = MedicalAsset::query()->lockForUpdate()->findOrFail($alat->id);
            $kode = $data['kode'] ?? $alat->kode;
            $this->periksaUnik($kode, $data['nomor_seri'] ?? null, $alat->id);

            $alat->fill([
                'kode' => $kode,
                'nama' => $data['nama'],
                'nomor_seri' => $data['nomor_seri'] ?? null,
                'merk_model' => $data['merk_model'] ?? null,
                'kalibrasi_berikutnya' => $data['kalibrasi_berikutnya'] ?? null,
                'catatan' => $data['catatan'] ?? null,
            ]);
            $label = ['kode' => 'kode', 'nama' => 'nama', 'nomor_seri' => 'nomor seri', 'merk_model' => 'merk/model',
                'kalibrasi_berikutnya' => 'jadwal kalibrasi', 'catatan' => 'catatan'];
            $berubah = array_values(array_intersect_key($label, $alat->getDirty()));
            if ($berubah === []) {
                return $alat;
            }
            $alat->updated_by = $user->id;
            $alat->save();
            $alat->events()->create([
                'jenis' => JenisEventAlat::UbahData, 'keterangan' => 'Diubah: '.implode(', ', $berubah).'.',
                'lokasi' => $alat->lokasi, 'status' => $alat->status, 'kalibrasi_berikutnya' => $alat->kalibrasi_berikutnya, 'user_id' => $user->id,
            ]);
            AuditLogService::record($user->id, 'medical_asset.update', "Data alat reusable {$alat->kode} diubah.", null, ['id' => $alat->id, 'kolom' => $berubah]);

            return $alat;
        });
    }

    /** @param  array{jenis: string, lokasi: string, status: string, keterangan: ?string, kalibrasi_berikutnya: ?string}  $data */
    public function catatEvent(MedicalAsset $alat, array $data, User $user): MedicalAsset
    {
        return DB::transaction(function () use ($alat, $data, $user) {
            $alat = MedicalAsset::query()->lockForUpdate()->findOrFail($alat->id);
            $jenis = JenisEventAlat::from($data['jenis']);
            $status = StatusAlat::from($data['status']);
            $lokasi = $data['lokasi'];

            if ($jenis === JenisEventAlat::MutasiLokasi && mb_strtolower($lokasi) === mb_strtolower($alat->lokasi)) {
                throw ValidationException::withMessages(['lokasi' => 'Mutasi lokasi harus ke lokasi yang berbeda.']);
            }
            if ($jenis === JenisEventAlat::PerubahanStatus && $status === $alat->status) {
                throw ValidationException::withMessages(['status' => 'Pilih status yang berbeda dari status saat ini.']);
            }
            if ($data['kalibrasi_berikutnya'] !== null && $jenis !== JenisEventAlat::Kalibrasi) {
                throw ValidationException::withMessages(['kalibrasiBerikutnya' => 'Jadwal kalibrasi hanya ditetapkan lewat event kalibrasi.']);
            }

            $alat->events()->create([
                'jenis' => $jenis, 'keterangan' => $data['keterangan'] ?? "Pencatatan {$jenis->label()} pada unit alat.",
                'lokasi_sebelum' => $alat->lokasi, 'lokasi' => $lokasi, 'status_sebelum' => $alat->status, 'status' => $status,
                'kalibrasi_berikutnya' => $data['kalibrasi_berikutnya'], 'user_id' => $user->id,
            ]);
            $alat->forceFill([
                'lokasi' => $lokasi, 'status' => $status, 'updated_by' => $user->id,
                ...($data['kalibrasi_berikutnya'] !== null ? ['kalibrasi_berikutnya' => $data['kalibrasi_berikutnya']] : []),
            ])->save();
            AuditLogService::record($user->id, 'medical_asset.event', "Event {$jenis->label()} alat {$alat->kode} dicatat.", null, ['id' => $alat->id, 'jenis' => $jenis->value]);

            return $alat;
        });
    }

    private function periksaUnik(string $kode, ?string $seri, ?int $kecuali): void
    {
        $q = fn () => MedicalAsset::query()->when($kecuali, fn ($q, $id) => $q->whereKeyNot($id));
        if ($q()->whereRaw('LOWER(kode) = ?', [mb_strtolower($kode)])->exists()) {
            throw ValidationException::withMessages(['kode' => "Kode aset {$kode} sudah dipakai."]);
        }
        if ($seri !== null && $q()->whereRaw('LOWER(nomor_seri) = ?', [mb_strtolower($seri)])->exists()) {
            throw ValidationException::withMessages(['nomorSerial' => "Nomor serial {$seri} sudah terdaftar pada alat lain."]);
        }
    }
}
