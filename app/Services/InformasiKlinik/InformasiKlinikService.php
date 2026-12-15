<?php

namespace App\Services\InformasiKlinik;

use App\Enums\InformasiKlinik\KategoriInformasi;
use App\Enums\InformasiKlinik\KecepatanTeksBerjalan;
use App\Models\ClinicDisplayInfo;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

/**
 * Manajemen Klinik > Informasi Klinik.
 *
 * - Identitas klinik memakai key settings yang sama dengan panel NAVA (`institution_*` + logo
 *   MediaAsset di disk public), sehingga nama/alamat/telepon/logo di NAVA, tiket kiosk, dan
 *   frontend selalu sama. Email, situs web, dan catatan tiket adalah key baru.
 * - Informasi layar antrean = tabel `clinic_display_infos`; pengaturan teks berjalan = settings.
 *
 * Tidak ada data pasien; ringkasan publik (`publik()`) boleh dibaca layar/kiosk tanpa login.
 */
class InformasiKlinikService
{
    /** Kolom profil => key settings. */
    private const PROFIL = [
        'nama_klinik' => 'institution_name',
        'slogan' => 'institution_tagline',
        'alamat' => 'institution_address',
        'telepon' => 'institution_phone',
        'email' => 'institution_email',
        'situs_web' => 'institution_website',
        'catatan_tiket' => 'institution_ticket_note',
    ];

    private const KEY_PROFIL_DIUBAH = 'institution_profile_updated_at';

    private const KEY_TEKS_BERJALAN = 'clinic_display_ticker';

    private const GROUP = 'general';

    public const TEKS_BERJALAN_BAWAAN = ['aktif' => true, 'kecepatan' => 'normal', 'jeda_ms' => 1200];

    public function __construct(private readonly SettingsService $settings) {}

    /** @return array<string, string|null> */
    public function profil(): array
    {
        $hasil = [];
        foreach (self::PROFIL as $kolom => $key) {
            $hasil[$kolom] = $this->settings->getString($key, '') ?? '';
        }
        if ($hasil['nama_klinik'] === '') {
            $hasil['nama_klinik'] = $this->settings->institutionName();
        }
        $hasil['logo_url'] = $this->settings->institutionLogoUrl();
        $hasil['diperbarui_at'] = $this->settings->getString(self::KEY_PROFIL_DIUBAH);

        return $hasil;
    }

    /**
     * @param  array<string, string>  $data  kolom PROFIL
     * @return array<string, string|null>
     */
    public function simpanProfil(array $data, ?UploadedFile $logo, bool $hapusLogo, User $aktor): array
    {
        $lama = $this->profil();
        $berubah = [];

        foreach (self::PROFIL as $kolom => $key) {
            $nilai = trim((string) ($data[$kolom] ?? ''));
            if ($nilai !== ($lama[$kolom] ?? '')) {
                $berubah[] = $kolom;
            }
            $this->settings->setString($key, $nilai, self::GROUP);
        }

        $logoStatus = 'tetap';
        if ($logo !== null) {
            $this->settings->saveInstitutionLogo($logo);
            $logoStatus = 'diganti';
        } elseif ($hapusLogo && $lama['logo_url'] !== null) {
            $this->settings->removeInstitutionLogo();
            $logoStatus = 'dihapus';
        }

        $this->settings->setString(self::KEY_PROFIL_DIUBAH, now()->toIso8601String(), self::GROUP);

        AuditLogService::record($aktor->id, 'clinic_info.profile.update', 'Informasi klinik diubah', null, [
            'berubah' => $berubah,
            'logo' => $logoStatus,
        ]);

        return $this->profil();
    }

    /** @return array{aktif: bool, kecepatan: string, jeda_ms: int} */
    public function teksBerjalan(): array
    {
        $tersimpan = $this->settings->get(self::KEY_TEKS_BERJALAN, []);
        $tersimpan = is_array($tersimpan) ? array_intersect_key($tersimpan, self::TEKS_BERJALAN_BAWAAN) : [];
        $hasil = [...self::TEKS_BERJALAN_BAWAAN, ...$tersimpan];

        return [
            'aktif' => (bool) $hasil['aktif'],
            'kecepatan' => KecepatanTeksBerjalan::tryFrom((string) $hasil['kecepatan'])?->value ?? 'normal',
            'jeda_ms' => (int) $hasil['jeda_ms'],
        ];
    }

    /**
     * @param  array{aktif: bool, kecepatan: string, jeda_ms: int}  $data
     * @return array{aktif: bool, kecepatan: string, jeda_ms: int}
     */
    public function simpanTeksBerjalan(array $data, User $aktor): array
    {
        $lama = $this->teksBerjalan();
        $baru = ['aktif' => (bool) $data['aktif'], 'kecepatan' => $data['kecepatan'], 'jeda_ms' => (int) $data['jeda_ms']];
        $this->settings->set(self::KEY_TEKS_BERJALAN, $baru, self::GROUP);

        AuditLogService::record($aktor->id, 'clinic_info.ticker.update', 'Pengaturan teks berjalan diubah', null, [
            'sebelum' => $lama,
            'sesudah' => $baru,
        ]);

        return $this->teksBerjalan();
    }

    /** @return Collection<int, ClinicDisplayInfo> */
    public function daftarInformasi(): Collection
    {
        return ClinicDisplayInfo::query()->with('pengubah:id,name,email')->terurut()->get();
    }

    /**
     * Buat (model null) atau ubah item informasi.
     *
     * @param  array{kategori?: string, judul: string, deskripsi: string, kontak_atau_jam: ?string, tautan_reservasi: ?string, urutan: int, is_active: bool}  $data
     */
    public function simpanInformasi(?ClinicDisplayInfo $item, array $data, User $aktor): ClinicDisplayInfo
    {
        $baru = $item === null;
        $item ??= new ClinicDisplayInfo(['kategori' => $data['kategori']]);
        // Kategori tidak bisa dipindah setelah dibuat (item selalu diubah dari tab-nya sendiri).
        unset($data['kategori']);

        $item->fill([...$data, 'updated_by' => $aktor->id]);
        $berubah = $baru ? [] : array_keys($item->getDirty());
        $item->save();

        AuditLogService::record(
            $aktor->id,
            $baru ? 'clinic_info.item.create' : 'clinic_info.item.update',
            ($baru ? 'Informasi layar antrean ditambahkan: ' : 'Informasi layar antrean diubah: ').$item->judul,
            null,
            ['id' => $item->id, 'kategori' => $item->kategori->value, 'berubah' => array_values(array_diff($berubah, ['updated_by', 'updated_at']))],
        );

        return $item->load('pengubah:id,name,email');
    }

    public function hapusInformasi(ClinicDisplayInfo $item, User $aktor): void
    {
        $item->delete();

        AuditLogService::record($aktor->id, 'clinic_info.item.delete', 'Informasi layar antrean dihapus: '.$item->judul, null, [
            'id' => $item->id,
            'kategori' => $item->kategori->value,
        ]);
    }

    /**
     * Ringkasan untuk layar antrean / kiosk (publik, tanpa login): identitas klinik, pengaturan
     * teks berjalan, dan informasi aktif saja.
     */
    public function publik(): array
    {
        $profil = $this->profil();
        $aktif = ClinicDisplayInfo::query()->where('is_active', true)->terurut()->get();
        $kelompok = fn (KategoriInformasi $k) => $aktif->where('kategori', $k)->values()->map(fn (ClinicDisplayInfo $i): array => [
            'judul' => $i->judul,
            'deskripsi' => $i->deskripsi,
            'kontakAtauJam' => $i->kontak_atau_jam,
            'tautanReservasi' => $i->tautan_reservasi,
        ])->all();
        $teks = $this->teksBerjalan();

        return [
            'klinik' => [
                'nama' => $profil['nama_klinik'],
                'slogan' => $profil['slogan'],
                'alamat' => $profil['alamat'],
                'telepon' => $profil['telepon'],
                'email' => $profil['email'],
                'situsWeb' => $profil['situs_web'],
                'catatanTiket' => $profil['catatan_tiket'],
                'logoUrl' => $profil['logo_url'],
            ],
            'teksBerjalan' => [
                'aktif' => $teks['aktif'],
                'kecepatan' => $teks['kecepatan'],
                'jedaMs' => $teks['jeda_ms'],
                'pesan' => $teks['aktif'] ? $kelompok(KategoriInformasi::TeksBerjalan) : [],
            ],
            'jamOperasional' => $kelompok(KategoriInformasi::JamOperasional),
            'reservasiLayanan' => $kelompok(KategoriInformasi::ReservasiLayanan),
        ];
    }

    /** Bentuk JSON item untuk halaman admin. */
    public function format(ClinicDisplayInfo $i): array
    {
        return [
            'id' => $i->id,
            'kategori' => $i->kategori->value,
            'judul' => $i->judul,
            'deskripsi' => $i->deskripsi,
            'kontakAtauJam' => $i->kontak_atau_jam,
            'tautanReservasi' => $i->tautan_reservasi,
            'urutan' => $i->urutan,
            'status' => $i->is_active ? 'aktif' : 'nonaktif',
            'diperbaruiOleh' => $i->pengubah?->email ?: ($i->pengubah?->name ?? '-'),
            'diperbaruiAt' => $i->updated_at?->toIso8601String(),
        ];
    }

    /** Bentuk JSON profil untuk halaman admin. */
    public function formatProfil(array $p): array
    {
        return [
            'logoUrl' => $p['logo_url'],
            'namaKlinik' => $p['nama_klinik'],
            'slogan' => $p['slogan'],
            'alamatKlinik' => $p['alamat'],
            'nomorTelepon' => $p['telepon'],
            'email' => $p['email'],
            'situsWeb' => $p['situs_web'],
            'catatanTiketAntrean' => $p['catatan_tiket'],
            'diperbaruiAt' => $p['diperbarui_at'],
        ];
    }

    /** @param  array{aktif: bool, kecepatan: string, jeda_ms: int}  $t */
    public function formatTeksBerjalan(array $t): array
    {
        return ['aktif' => $t['aktif'], 'kecepatan' => $t['kecepatan'], 'jedaMs' => $t['jeda_ms']];
    }
}
