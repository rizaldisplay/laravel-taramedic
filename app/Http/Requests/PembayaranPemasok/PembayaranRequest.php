<?php

namespace App\Http\Requests\PembayaranPemasok;

use App\Enums\Pengadaan\MetodeBayarPemasok;
use App\Models\SupplierPayment;
use App\Services\Pengadaan\PembayaranPemasokService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /pembayaran-pemasok dan PUT /pembayaran-pemasok/{id} (hanya draft; hak per objek dicek di controller).
 * Body: pemasokId, tanggalBayar (Y-m-d), metode, referensi?, catatan?, alokasi[{fakturId, jumlah}],
 *       ajukan? (POST saja: simpan lalu langsung ajukan ke Pusat Persetujuan).
 */
class PembayaranRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SupplierPayment::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'pemasokId' => ['required', 'integer'],
            'tanggalBayar' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'metode' => ['required', Rule::enum(MetodeBayarPemasok::class)],
            'referensi' => ['nullable', 'string', 'max:100'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'alokasi' => ['required', 'array', 'min:1', 'max:'.PembayaranPemasokService::MAKS_ALOKASI],
            'alokasi.*.fakturId' => ['required', 'integer'],
            'alokasi.*.jumlah' => ['required', 'numeric', 'gt:0', 'max:9999999999999', 'decimal:0,2'],
            'ajukan' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'pemasokId.required' => 'Pilih pemasok.',
            'tanggalBayar.required' => 'Tanggal bayar wajib diisi.',
            'tanggalBayar.date_format' => 'Format tanggal bayar tidak valid.',
            'tanggalBayar.before_or_equal' => 'Tanggal bayar tidak boleh di masa depan.',
            'metode.required' => 'Pilih metode pembayaran.',
            'metode.enum' => 'Metode pembayaran tidak dikenal.',
            'alokasi.required' => 'Alokasikan ke minimal satu faktur.',
            'alokasi.min' => 'Alokasikan ke minimal satu faktur.',
            'alokasi.max' => 'Maksimal '.PembayaranPemasokService::MAKS_ALOKASI.' faktur per pembayaran.',
            'alokasi.*.fakturId.required' => 'Pilih faktur.',
            'alokasi.*.jumlah.required' => 'Isi nominal yang dialokasikan.',
            'alokasi.*.jumlah.gt' => 'Nominal harus lebih dari 0.',
            'alokasi.*.jumlah.decimal' => 'Nominal maksimal 2 angka desimal.',
        ];
    }

    /** @return array<string, mixed> kolom supplier_payments + alokasi */
    public function kolom(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return [
            'supplier_id' => (int) $v['pemasokId'],
            'tanggal_bayar' => $v['tanggalBayar'],
            'metode' => $v['metode'],
            'referensi' => $teks('referensi'),
            'catatan' => $teks('catatan'),
            'alokasi' => array_map(fn ($a) => [
                'supplier_invoice_id' => (int) $a['fakturId'],
                'jumlah' => number_format((float) $a['jumlah'], 2, '.', ''),
            ], array_values($v['alokasi'])),
        ];
    }

    public function ajukan(): bool
    {
        return (bool) $this->validated('ajukan', false);
    }
}
