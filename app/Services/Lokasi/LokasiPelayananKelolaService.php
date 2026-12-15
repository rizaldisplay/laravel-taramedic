<?php

namespace App\Services\Lokasi;

use App\DTOs\Masterdata\LokasiData;
use App\Enums\Masterdata\Lokasi\StatusLokasi;
use App\Enums\Masterdata\Lokasi\TipeLokasi;
use App\Exceptions\LokasiConflictException;
use App\Models\Appointment;
use App\Models\Poli;
use App\Models\ServiceLocation;
use App\Models\Visit;
use App\Models\WorkerPlacement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Manajemen Klinik > Organisasi > Lokasi Pelayanan: denah (pohon) lengkap, keterkaitan, ekspor, dan impor CSV.
 * Pembuatan/pengubahan tetap lewat LokasiPelayananService (aturan induk, fasyankes, status + event audit yang sama).
 */
class LokasiPelayananKelolaService
{
    /** Kolom CSV (template, ekspor, impor). Ubah bersama `csvLokasiPelayanan.ts` frontend. */
    public const KOLOM = ['kode', 'nama', 'tipe', 'induk_kode', 'poli_kode', 'deskripsi', 'status'];

    public const MAKS_BARIS = 500;

    /** Batas lokasi yang dikirim untuk denah (satu klinik jauh di bawah ini). */
    public const MAKS_POHON = 2000;

    public function __construct(private readonly LokasiPelayananService $lokasi) {}

    /** Semua lokasi (datar, urut nama); frontend menyusun pohonnya dari `indukId`. */
    public function pohon(): Collection
    {
        return ServiceLocation::query()
            ->with(['induk:id,name', 'facility:id,name', 'poli:id,name'])
            ->orderBy('name')
            ->limit(self::MAKS_POHON)
            ->get();
    }

    /**
     * Data yang merujuk lokasi ini. Tanpa data pasien: kunjungan & jadwal hanya berupa jumlah.
     *
     * @return array<string, mixed>
     */
    public function keterkaitan(ServiceLocation $lokasi): array
    {
        $hariIni = now(config('sdmk.timezone', 'Asia/Jakarta'))->toDateString();

        $anak = $lokasi->children()->orderByDesc('is_active')->orderBy('name')->get(['id', 'kode', 'name', 'tipe', 'is_active']);
        $penempatan = WorkerPlacement::query()
            ->with('healthWorker')
            ->where('service_location_id', $lokasi->id)
            ->where('status', 'Aktif')
            ->whereDate('tanggal_mulai', '<=', $hariIni)
            ->where(fn ($q) => $q->whereNull('tanggal_berakhir')->orWhereDate('tanggal_berakhir', '>=', $hariIni))
            ->get();

        return [
            'turunan' => $anak->map(fn (ServiceLocation $l): array => [
                'id' => $l->id, 'kode' => $l->kode, 'nama' => $l->name, 'tipe' => $l->tipe->value, 'aktif' => (bool) $l->is_active,
            ])->values(),
            'jumlahTurunan' => count($lokasi->descendantIds()),
            'penempatan' => $penempatan
                ->map(fn (WorkerPlacement $p): array => ['id' => $p->id, 'nama' => $p->healthWorker?->displayName() ?? '-', 'peran' => $p->peran, 'jabatan' => $p->jabatan])
                ->sortBy('nama')->values(),
            'kunjunganHariIni' => Visit::query()->where('service_location_id', $lokasi->id)->whereDate('visit_date', $hariIni)->where('status', '!=', 'Batal')->count(),
            'jadwalMendatang' => Appointment::query()->where('service_location_id', $lokasi->id)->whereDate('tanggal', '>=', $hariIni)->where('status', 'booked')->count(),
        ];
    }

    /** @param  array{search?: ?string, status?: ?string, tipe?: ?string}  $f */
    public function ekspor(array $f): StreamedResponse
    {
        $query = ServiceLocation::query()
            ->with(['induk:id,kode', 'poli:id,kode'])
            ->when($f['search'] ?? null, fn ($q, $s) => $q->search($s))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('is_active', $s === StatusLokasi::Aktif->value))
            ->when($f['tipe'] ?? null, fn ($q, $t) => $q->where('tipe', $t));

        // Induk ditulis sebelum turunannya agar file bisa diimpor ulang apa adanya.
        $urut = $this->urutkanInduk($query->get());

        // Sel diawali = + - @ dianggap rumus oleh Excel: beri awalan apostrof.
        $aman = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($urut, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, self::KOLOM);
            foreach ($urut as $l) {
                fputcsv($out, array_map($aman, [
                    $l->kode, $l->name, $l->tipe->value, $l->induk?->kode ?? '', $l->poli?->kode ?? '', $l->deskripsi ?? '',
                    $l->is_active ? StatusLokasi::Aktif->value : StatusLokasi::Nonaktif->value,
                ]));
            }
            fclose($out);
        }, 'lokasi-pelayanan-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Upsert per kode, berurutan (baris induk harus berada di atas turunannya atau sudah ada).
     * Baris gagal dilaporkan tanpa menggagalkan baris lain. Sel kosong pada lokasi yang sudah ada tidak menimpa nilai lama.
     *
     * @param  list<array<string, mixed>>  $baris
     * @return array{dibuat: int, diubah: int, gagal: list<array{baris: int, kode: string, pesan: string}>}
     */
    public function impor(array $baris, ?int $userId): array
    {
        $hasil = ['dibuat' => 0, 'diubah' => 0, 'gagal' => []];

        foreach ($baris as $i => $b) {
            $nomor = isset($b['baris']) && is_numeric($b['baris']) ? (int) $b['baris'] : $i + 2;
            $kode = strtoupper(trim((string) ($b['kode'] ?? '')));
            $lama = $kode !== '' ? ServiceLocation::query()->where('kode', $kode)->first() : null;

            try {
                $data = $this->validasiBaris($b, $kode, $lama);
                if ($lama) {
                    $this->lokasi->update($lama, $data, $userId);
                    $hasil['diubah']++;
                } else {
                    $this->lokasi->register($data, $userId);
                    $hasil['dibuat']++;
                }
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $nomor, 'kode' => $kode, 'pesan' => collect($e->errors())->flatten()->first() ?? 'Data tidak valid.'];
            } catch (LokasiConflictException $e) {
                $hasil['gagal'][] = ['baris' => $nomor, 'kode' => $kode, 'pesan' => $e->getMessage()];
            }
        }

        return $hasil;
    }

    private function validasiBaris(array $b, string $kode, ?ServiceLocation $lama): LokasiData
    {
        $teks = fn (string $k) => trim((string) ($b[$k] ?? ''));
        $tipe = $this->cocokkan($teks('tipe'), TipeLokasi::values());
        $status = $this->cocokkan($teks('status'), StatusLokasi::values());

        $indukKode = strtoupper($teks('induk_kode'));
        $poliKode = strtoupper($teks('poli_kode'));
        $induk = $indukKode !== '' ? ServiceLocation::query()->where('kode', $indukKode)->first() : null;
        $poli = $poliKode !== '' ? Poli::query()->where('kode', $poliKode)->first() : null;

        if ($indukKode !== '' && ! $induk) {
            throw ValidationException::withMessages(['induk_kode' => "Induk dengan kode {$indukKode} tidak ditemukan. Letakkan baris induk di atas turunannya."]);
        }
        if ($poliKode !== '' && ! $poli) {
            throw ValidationException::withMessages(['poli_kode' => "Unit/poli dengan kode {$poliKode} tidak ditemukan."]);
        }

        $tipeAkhir = $tipe ?? ($teks('tipe') === '' ? $lama?->tipe->value : $teks('tipe'));
        $input = [
            'kode' => $kode,
            'nama' => $teks('nama') !== '' ? $teks('nama') : $lama?->name,
            'tipe' => $tipeAkhir,
            'indukId' => $induk?->id ?? $lama?->induk_id,
            // Poli hanya untuk Ruang: bila tipe berubah dari Ruang, kaitan poli lama dilepas.
            'poliId' => $poli?->id ?? ($tipeAkhir === TipeLokasi::Ruang->value ? $lama?->poli_id : null),
            'deskripsi' => $teks('deskripsi') !== '' ? $teks('deskripsi') : $lama?->deskripsi,
            'status' => $status ?? ($teks('status') === '' ? ($lama ? ($lama->is_active ? 'Aktif' : 'Nonaktif') : 'Aktif') : $teks('status')),
        ];

        $v = Validator::make($input, [
            'kode' => ['required', 'regex:/^[A-Z0-9][A-Z0-9-]{1,29}$/'],
            'nama' => ['required', 'string', 'min:2', 'max:100', Rule::unique('service_locations', 'name')->ignore($lama?->id)],
            'tipe' => ['required', Rule::enum(TipeLokasi::class)],
            'indukId' => ['nullable', 'integer'],
            'poliId' => ['nullable', 'integer', 'prohibited_unless:tipe,Ruang', Rule::exists('polis', 'id')->where('is_active', true)],
            'deskripsi' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::enum(StatusLokasi::class)],
        ], [
            'kode.regex' => 'Kode hanya huruf besar, angka, dan tanda hubung (2–30 karakter).',
            'nama.unique' => 'Nama sudah dipakai lokasi lain.',
            'tipe.enum' => 'Tipe harus salah satu: '.implode(', ', TipeLokasi::values()).'.',
            'status.enum' => 'Status harus Aktif atau Nonaktif.',
            'poliId.prohibited_unless' => 'poli_kode hanya boleh diisi untuk tipe Ruang.',
            'poliId.exists' => 'Unit/poli tidak aktif.',
        ], ['kode' => 'kode', 'nama' => 'nama', 'tipe' => 'tipe', 'deskripsi' => 'deskripsi', 'status' => 'status'])->validate();

        if ($lama && $v['indukId'] !== null && ((int) $v['indukId'] === $lama->id || in_array((int) $v['indukId'], $lama->descendantIds(), true))) {
            throw new LokasiConflictException('indukId', 'Induk tidak boleh lokasi itu sendiri atau turunannya.');
        }

        return LokasiData::fromArray([...$v, 'fasyankesId' => $lama?->facility_id]);
    }

    /** Urutkan agar setiap induk muncul sebelum turunannya (penelusuran per tingkat). */
    private function urutkanInduk(Collection $semua): array
    {
        $ids = $semua->pluck('id')->flip();
        $perInduk = $semua->sortBy('name')->groupBy(fn (ServiceLocation $l) => $l->induk_id && $ids->has($l->induk_id) ? $l->induk_id : 0);
        $hasil = [];
        $antre = [0];
        $dilihat = [];
        while ($antre) {
            $id = array_shift($antre);
            foreach ($perInduk->get($id, collect()) as $l) {
                if (isset($dilihat[$l->id])) {
                    continue;
                }
                $dilihat[$l->id] = true;
                $hasil[] = $l;
                $antre[] = $l->id;
            }
        }

        // Sisa (data siklus yang rusak) tetap diekspor.
        foreach ($semua as $l) {
            if (! isset($dilihat[$l->id])) {
                $hasil[] = $l;
            }
        }

        return $hasil;
    }

    /** Cocokkan teks bebas ("ruang", "AKTIF") ke nilai enum, atau null. */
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
