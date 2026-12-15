<?php

namespace App\Http\Requests\Pengaturan;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * POST /pengaturan/metode-pembayaran (multipart: field bersarang + qrisGambar opsional).
 * Field metode yang aktif wajib lengkap; metode nonaktif boleh kosong.
 */
class SimpanMetodePembayaranRequest extends FormRequest
{
    public const MAKS_GAMBAR_KB = 5120;

    public function authorize(): bool
    {
        return $this->user()?->can('payment-methods.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $rapi = fn (mixed $v) => is_string($v) ? trim($v) : $v;
        $bagian = [];
        foreach (['transferBank', 'debitEdc', 'qris'] as $kunci) {
            $nilai = $this->input($kunci);
            $bagian[$kunci] = is_array($nilai) ? array_map($rapi, $nilai) : $nilai;
        }

        if (is_array($bagian['transferBank']) && is_string($bagian['transferBank']['nomorRekening'] ?? null)) {
            $bagian['transferBank']['nomorRekening'] = preg_replace('/[\s.\-]/', '', $bagian['transferBank']['nomorRekening']);
        }

        $this->merge($bagian);
    }

    public function rules(): array
    {
        $teks = ['nullable', 'string', 'max:100'];

        return [
            'transferBank' => ['required', 'array'],
            'transferBank.aktif' => ['required', 'boolean'],
            'transferBank.namaMetode' => ['required', 'string', 'max:50'],
            'transferBank.namaBank' => ['required_if_accepted:transferBank.aktif', ...$teks],
            'transferBank.namaPemilikRekening' => ['required_if_accepted:transferBank.aktif', ...$teks],
            'transferBank.nomorRekening' => ['required_if_accepted:transferBank.aktif', 'nullable', 'regex:/^[0-9]{5,30}$/'],
            'transferBank.petunjuk' => ['nullable', 'string', 'max:500'],

            'debitEdc' => ['required', 'array'],
            'debitEdc.aktif' => ['required', 'boolean'],
            'debitEdc.namaMetode' => ['required', 'string', 'max:50'],
            'debitEdc.namaMerchant' => ['required_if_accepted:debitEdc.aktif', ...$teks],
            'debitEdc.idTerminal' => ['required_if_accepted:debitEdc.aktif', 'nullable', 'regex:/^[A-Za-z0-9\-]{1,30}$/'],
            'debitEdc.petunjuk' => ['nullable', 'string', 'max:500'],

            'qris' => ['required', 'array'],
            'qris.aktif' => ['required', 'boolean'],
            'qris.namaMetode' => ['required', 'string', 'max:50'],
            'qris.namaMerchant' => ['required_if_accepted:qris.aktif', ...$teks],
            'qris.idMerchant' => ['nullable', 'regex:/^[A-Za-z0-9\-]{1,50}$/'],
            'qris.petunjuk' => ['nullable', 'string', 'max:500'],

            // SVG sengaja tidak diterima (bisa berisi skrip).
            'qrisGambar' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:'.self::MAKS_GAMBAR_KB],
            'hapusGambarQris' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'transferBank.nomorRekening.regex' => 'Nomor rekening hanya angka, 5–30 digit.',
            'debitEdc.idTerminal.regex' => 'ID terminal EDC hanya huruf, angka, atau tanda hubung (maks. 30).',
            'qris.idMerchant.regex' => 'ID merchant (NMID) hanya huruf, angka, atau tanda hubung (maks. 50).',
            'qrisGambar.mimes' => 'Format gambar QRIS harus PNG, JPEG, atau WebP.',
            'qrisGambar.mimetypes' => 'Format gambar QRIS harus PNG, JPEG, atau WebP.',
            'qrisGambar.max' => 'Ukuran gambar QRIS maksimal 5 MiB.',
            '*.required_if_accepted' => ':attribute wajib diisi bila metode aktif.',
        ];
    }

    public function attributes(): array
    {
        return [
            'transferBank.namaMetode' => 'nama metode transfer bank',
            'transferBank.namaBank' => 'nama bank',
            'transferBank.namaPemilikRekening' => 'nama pemilik rekening',
            'transferBank.nomorRekening' => 'nomor rekening',
            'transferBank.petunjuk' => 'petunjuk transfer bank',
            'debitEdc.namaMetode' => 'nama metode kartu debit',
            'debitEdc.namaMerchant' => 'nama merchant EDC',
            'debitEdc.idTerminal' => 'ID terminal EDC',
            'debitEdc.petunjuk' => 'petunjuk kartu debit',
            'qris.namaMetode' => 'nama metode QRIS',
            'qris.namaMerchant' => 'nama merchant QRIS',
            'qris.idMerchant' => 'ID merchant QRIS',
            'qris.petunjuk' => 'petunjuk QRIS',
            'qrisGambar' => 'gambar QRIS',
        ];
    }

    /** @return array{transfer_bank: array, debit_edc: array, qris: array} */
    public function toData(): array
    {
        $v = $this->validated();
        $s = fn (?string $x) => $x ?? '';

        return [
            'transfer_bank' => [
                'aktif' => (bool) $v['transferBank']['aktif'],
                'nama_metode' => $v['transferBank']['namaMetode'],
                'nama_bank' => $s($v['transferBank']['namaBank'] ?? null),
                'nama_pemilik' => $s($v['transferBank']['namaPemilikRekening'] ?? null),
                'nomor_rekening' => $s($v['transferBank']['nomorRekening'] ?? null),
                'petunjuk' => $s($v['transferBank']['petunjuk'] ?? null),
            ],
            'debit_edc' => [
                'aktif' => (bool) $v['debitEdc']['aktif'],
                'nama_metode' => $v['debitEdc']['namaMetode'],
                'nama_merchant' => $s($v['debitEdc']['namaMerchant'] ?? null),
                'id_terminal' => $s($v['debitEdc']['idTerminal'] ?? null),
                'petunjuk' => $s($v['debitEdc']['petunjuk'] ?? null),
            ],
            'qris' => [
                'aktif' => (bool) $v['qris']['aktif'],
                'nama_metode' => $v['qris']['namaMetode'],
                'nama_merchant' => $s($v['qris']['namaMerchant'] ?? null),
                'id_merchant' => $s($v['qris']['idMerchant'] ?? null),
                'petunjuk' => $s($v['qris']['petunjuk'] ?? null),
            ],
        ];
    }

    public function gambar(): ?UploadedFile
    {
        $f = $this->file('qrisGambar');

        return $f instanceof UploadedFile ? $f : null;
    }

    public function hapusGambar(): bool
    {
        return (bool) ($this->validated('hapusGambarQris') ?? false);
    }
}
