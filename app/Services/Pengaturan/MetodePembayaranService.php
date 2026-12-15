<?php

namespace App\Services\Pengaturan;

use App\Models\User;
use App\Services\AuditLogService;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Metode pembayaran non-tunai klinik (transfer bank, kartu debit/EDC, QRIS statis).
 * Disimpan di tabel settings (key payment_methods). Gambar QRIS resmi ada di disk privat dan
 * hanya disajikan lewat URL bertanda tangan (tag <img> tidak membawa token JWT).
 */
class MetodePembayaranService
{
    public const KEY = 'payment_methods';

    private const GROUP = 'payment';

    private const FOLDER = 'payment/qris';

    public function __construct(private readonly SettingsService $settings) {}

    /** @return array{transfer_bank: array, debit_edc: array, qris: array, updated_at: ?string} */
    public function konfigurasi(): array
    {
        $tersimpan = $this->settings->get(self::KEY, []);
        $tersimpan = is_array($tersimpan) ? $tersimpan : [];
        $bawaan = self::bawaan();

        return [
            'transfer_bank' => [...$bawaan['transfer_bank'], ...($tersimpan['transfer_bank'] ?? [])],
            'debit_edc' => [...$bawaan['debit_edc'], ...($tersimpan['debit_edc'] ?? [])],
            'qris' => [...$bawaan['qris'], ...($tersimpan['qris'] ?? [])],
            'updated_at' => $tersimpan['updated_at'] ?? null,
        ];
    }

    /**
     * @param  array{transfer_bank: array, debit_edc: array, qris: array}  $data
     */
    public function simpan(array $data, ?UploadedFile $gambar, bool $hapusGambar, User $aktor): array
    {
        $lama = $this->konfigurasi();
        $qris = [...$lama['qris'], ...$data['qris']];

        $adaGambar = $gambar !== null || (! $hapusGambar && $lama['qris']['gambar_path'] !== null);
        if ($qris['aktif'] && ! $adaGambar) {
            throw ValidationException::withMessages(['qrisGambar' => 'Unggah gambar QRIS resmi sebelum mengaktifkan QRIS.']);
        }

        $disk = Storage::disk($this->disk());
        $pathBaru = null;
        if ($gambar !== null) {
            $pathBaru = $gambar->storeAs(self::FOLDER, Str::uuid().'.'.$gambar->extension(), $this->disk());
            $qris['gambar_path'] = $pathBaru;
            $qris['gambar_nama'] = Str::limit(basename($gambar->getClientOriginalName()), 120, '');
            $qris['gambar_versi'] = Str::random(12);
        } elseif ($hapusGambar) {
            $qris['gambar_path'] = null;
            $qris['gambar_nama'] = null;
            $qris['gambar_versi'] = null;
        }

        $baru = [
            'transfer_bank' => [...$lama['transfer_bank'], ...$data['transfer_bank']],
            'debit_edc' => [...$lama['debit_edc'], ...$data['debit_edc']],
            'qris' => $qris,
            'updated_at' => now()->toIso8601String(),
            'updated_by' => $aktor->id,
        ];

        try {
            $this->settings->set(self::KEY, $baru, self::GROUP);
        } catch (\Throwable $e) {
            if ($pathBaru !== null) {
                $disk->delete($pathBaru);
            }
            throw $e;
        }

        // File lama dibuang setelah pengaturan baru tersimpan.
        $pathLama = $lama['qris']['gambar_path'];
        if ($pathLama !== null && $pathLama !== $qris['gambar_path']) {
            $disk->delete($pathLama);
        }

        AuditLogService::record($aktor->id, 'payment_methods.update', 'Pengaturan metode pembayaran diubah', null, [
            'berubah' => $this->bagianBerubah($lama, $baru),
            'qris_gambar' => $gambar !== null ? 'diganti' : ($hapusGambar ? 'dihapus' : 'tetap'),
        ]);

        return $this->konfigurasi();
    }

    /** Path + mime gambar QRIS untuk disajikan, atau null. @return array{path: string, mime: string}|null */
    public function gambar(): ?array
    {
        $path = $this->konfigurasi()['qris']['gambar_path'];
        if ($path === null || ! Storage::disk($this->disk())->exists($path)) {
            return null;
        }

        $mime = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return ['path' => $path, 'mime' => $mime];
    }

    /** Disk privat (storage/app/private), sama seperti berkas SDMK; bukan disk public. */
    public function disk(): string
    {
        return 'local';
    }

    /** URL bertanda tangan 30 menit; versi berubah tiap unggah agar cache browser tidak menampilkan gambar lama. */
    public function gambarUrl(array $qris): ?string
    {
        if (($qris['gambar_path'] ?? null) === null) {
            return null;
        }

        return URL::temporarySignedRoute('pengaturan.metode-pembayaran.qris', now()->addMinutes(30), ['v' => $qris['gambar_versi'] ?? '0']);
    }

    /** @return array{transfer_bank: array, debit_edc: array, qris: array} */
    public static function bawaan(): array
    {
        return [
            'transfer_bank' => ['aktif' => false, 'nama_metode' => 'Transfer bank', 'nama_bank' => '', 'nama_pemilik' => '', 'nomor_rekening' => '', 'petunjuk' => ''],
            'debit_edc' => ['aktif' => false, 'nama_metode' => 'Kartu debit', 'nama_merchant' => '', 'id_terminal' => '', 'petunjuk' => ''],
            'qris' => ['aktif' => false, 'nama_metode' => 'QRIS', 'nama_merchant' => '', 'id_merchant' => '', 'petunjuk' => '', 'gambar_path' => null, 'gambar_nama' => null, 'gambar_versi' => null],
        ];
    }

    /** @return list<string> */
    private function bagianBerubah(array $lama, array $baru): array
    {
        $hasil = [];
        foreach (['transfer_bank', 'debit_edc', 'qris'] as $bagian) {
            foreach ($baru[$bagian] as $kolom => $nilai) {
                if (($lama[$bagian][$kolom] ?? null) !== $nilai && $kolom !== 'gambar_versi') {
                    $hasil[] = "{$bagian}.{$kolom}";
                }
            }
        }

        return $hasil;
    }
}
