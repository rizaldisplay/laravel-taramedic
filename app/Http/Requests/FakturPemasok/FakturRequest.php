<?php

namespace App\Http\Requests\FakturPemasok;

use App\Models\SupplierInvoice;
use App\Services\Pengadaan\FakturPemasokService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /faktur-pemasok dan PUT /faktur-pemasok/{id} (hanya draft; hak per objek dicek di controller).
 * Body: penerimaanId, nomorFaktur, tanggalFaktur (Y-m-d), jatuhTempo (Y-m-d), diskon?, ppn?, catatan?,
 *       items[{penerimaanItemId, jumlah, hargaSatuan}], posting? (POST saja: simpan lalu langsung posting).
 */
class FakturRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SupplierInvoice::class) ?? false;
    }

    public function rules(): array
    {
        $uang = ['numeric', 'min:0', 'max:9999999999999', 'decimal:0,2'];

        return [
            'penerimaanId' => ['required', 'integer'],
            'nomorFaktur' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\/\.\_ ]*$/'],
            'tanggalFaktur' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'jatuhTempo' => ['required', 'date_format:Y-m-d', 'after_or_equal:tanggalFaktur'],
            'diskon' => ['nullable', ...$uang],
            'ppn' => ['nullable', ...$uang],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:'.FakturPemasokService::MAKS_ITEM],
            'items.*.penerimaanItemId' => ['required', 'integer'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.hargaSatuan' => ['required', ...$uang],
            'posting' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'penerimaanId.required' => 'Pilih penerimaan (GR) yang ditagih.',
            'nomorFaktur.required' => 'Isi nomor faktur dari pemasok.',
            'nomorFaktur.regex' => 'Nomor faktur hanya boleh huruf, angka, spasi, dan tanda - / . _',
            'tanggalFaktur.required' => 'Tanggal faktur wajib diisi.',
            'tanggalFaktur.date_format' => 'Format tanggal faktur tidak valid.',
            'tanggalFaktur.before_or_equal' => 'Tanggal faktur tidak boleh di masa depan.',
            'jatuhTempo.required' => 'Jatuh tempo wajib diisi.',
            'jatuhTempo.date_format' => 'Format jatuh tempo tidak valid.',
            'jatuhTempo.after_or_equal' => 'Jatuh tempo tidak boleh sebelum tanggal faktur.',
            'diskon.min' => 'Diskon tidak boleh negatif.',
            'diskon.decimal' => 'Diskon maksimal 2 angka desimal.',
            'ppn.min' => 'PPN tidak boleh negatif.',
            'ppn.decimal' => 'PPN maksimal 2 angka desimal.',
            'items.required' => 'Tagih minimal satu baris penerimaan.',
            'items.min' => 'Tagih minimal satu baris penerimaan.',
            'items.max' => 'Maksimal '.FakturPemasokService::MAKS_ITEM.' baris per faktur.',
            'items.*.penerimaanItemId.required' => 'Pilih baris penerimaan.',
            'items.*.jumlah.required' => 'Isi jumlah ditagih.',
            'items.*.jumlah.integer' => 'Jumlah harus bilangan bulat.',
            'items.*.jumlah.min' => 'Jumlah minimal 1.',
            'items.*.hargaSatuan.required' => 'Isi harga satuan sesuai faktur.',
            'items.*.hargaSatuan.min' => 'Harga tidak boleh negatif.',
            'items.*.hargaSatuan.decimal' => 'Harga maksimal 2 angka desimal.',
        ];
    }

    /** @return array<string, mixed> kolom supplier_invoices + items */
    public function kolom(): array
    {
        $v = $this->validated();
        $catatan = isset($v['catatan']) ? trim((string) $v['catatan']) : '';
        $rp = fn ($n) => number_format((float) ($n ?? 0), 2, '.', '');

        return [
            'goods_receipt_id' => (int) $v['penerimaanId'],
            'nomor_faktur' => mb_strtoupper(trim($v['nomorFaktur'])),
            'tanggal_faktur' => $v['tanggalFaktur'],
            'jatuh_tempo' => $v['jatuhTempo'],
            'diskon' => $rp($v['diskon'] ?? 0),
            'ppn' => $rp($v['ppn'] ?? 0),
            'catatan' => $catatan !== '' ? $catatan : null,
            'items' => array_map(fn ($i) => [
                'goods_receipt_item_id' => (int) $i['penerimaanItemId'],
                'jumlah' => (int) $i['jumlah'],
                'harga_satuan' => $rp($i['hargaSatuan']),
            ], array_values($v['items'])),
        ];
    }

    public function posting(): bool
    {
        return (bool) $this->validated('posting', false);
    }
}
