<?php

namespace App\Http\Requests\PenerimaanBarang;

use App\Models\GoodsReceipt;
use App\Models\Warehouse;
use App\Rules\GudangAktif;
use App\Services\Pengadaan\PenerimaanBarangService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /penerimaan-barang dan PUT /penerimaan-barang/{id} (hanya draf; hak per objek dicek di controller).
 * Body: poId? (kosong = tanpa PO), pemasokId (wajib bila tanpa PO; dengan PO diambil dari PO), gudang,
 *       tanggalTerima (Y-m-d), nomorSuratJalan?, catatan?,
 *       items[{poItemId? (wajib bila dengan PO), produkId? & satuan? (wajib bila tanpa PO), nomorBatch,
 *              tanggalKedaluwarsa (Y-m-d), jumlah, hargaSatuan? (tanpa PO saja)}],
 *       posting? (POST saja: simpan lalu langsung posting).
 */
class PenerimaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', GoodsReceipt::class) ?? false;
    }

    public function rules(): array
    {
        $tanpaPo = blank($this->input('poId'));

        return [
            'poId' => ['nullable', 'integer'],
            'pemasokId' => [$tanpaPo ? 'required' : 'nullable', 'integer'],
            'gudang' => ['required', 'string', 'max:100', new GudangAktif($this->route('penerimaan')?->gudang)],
            'tanggalTerima' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'nomorSuratJalan' => ['nullable', 'string', 'max:60'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:'.PenerimaanBarangService::MAKS_ITEM],
            'items.*.poItemId' => [$tanpaPo ? 'prohibited' : 'required', 'integer'],
            'items.*.produkId' => [$tanpaPo ? 'required' : 'nullable', 'integer'],
            'items.*.satuan' => [$tanpaPo ? 'required' : 'nullable', 'string', 'max:30'],
            'items.*.nomorBatch' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\/\. ]*$/'],
            'items.*.tanggalKedaluwarsa' => ['required', 'date_format:Y-m-d', 'after:tanggalTerima'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.hargaSatuan' => [$tanpaPo ? 'nullable' : 'prohibited', 'numeric', 'min:0', 'max:9999999999999', 'decimal:0,2'],
            'posting' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'pemasokId.required' => 'Pilih pemasok untuk pembelian tanpa PO.',
            'gudang.required' => 'Gudang tujuan wajib diisi.',
            'tanggalTerima.required' => 'Tanggal terima wajib diisi.',
            'tanggalTerima.date_format' => 'Format tanggal terima tidak valid.',
            'tanggalTerima.before_or_equal' => 'Tanggal terima tidak boleh di masa depan.',
            'items.required' => 'Tambahkan minimal satu batch.',
            'items.min' => 'Tambahkan minimal satu batch.',
            'items.max' => 'Maksimal '.PenerimaanBarangService::MAKS_ITEM.' batch per penerimaan.',
            'items.*.poItemId.required' => 'Pilih item PO.',
            'items.*.poItemId.prohibited' => 'Item PO hanya untuk penerimaan dengan PO.',
            'items.*.produkId.required' => 'Pilih produk.',
            'items.*.satuan.required' => 'Pilih satuan.',
            'items.*.nomorBatch.required' => 'Isi nomor batch.',
            'items.*.nomorBatch.regex' => 'Nomor batch hanya boleh huruf, angka, spasi, dan tanda - / .',
            'items.*.tanggalKedaluwarsa.required' => 'Isi tanggal kedaluwarsa.',
            'items.*.tanggalKedaluwarsa.date_format' => 'Format tanggal kedaluwarsa tidak valid.',
            'items.*.tanggalKedaluwarsa.after' => 'Kedaluwarsa harus setelah tanggal terima (barang kedaluwarsa tidak boleh diterima).',
            'items.*.jumlah.required' => 'Isi jumlah diterima.',
            'items.*.jumlah.integer' => 'Jumlah harus bilangan bulat.',
            'items.*.jumlah.min' => 'Jumlah minimal 1.',
            'items.*.hargaSatuan.prohibited' => 'Harga penerimaan dengan PO diambil dari PO.',
            'items.*.hargaSatuan.min' => 'Harga tidak boleh negatif.',
            'items.*.hargaSatuan.decimal' => 'Harga maksimal 2 angka desimal.',
        ];
    }

    /** @return array<string, mixed> kolom goods_receipts + items */
    public function kolom(): array
    {
        $v = $this->validated();
        $teks = fn (array $a, string $k) => isset($a[$k]) && trim((string) $a[$k]) !== '' ? trim((string) $a[$k]) : null;

        return [
            'purchase_order_id' => isset($v['poId']) ? (int) $v['poId'] : null,
            'supplier_id' => isset($v['pemasokId']) ? (int) $v['pemasokId'] : null,
            'gudang' => Warehouse::namaKanonik($v['gudang']),
            'tanggal_terima' => $v['tanggalTerima'],
            'nomor_surat_jalan' => $teks($v, 'nomorSuratJalan'),
            'catatan' => $teks($v, 'catatan'),
            'items' => array_map(fn ($i) => [
                'purchase_order_item_id' => isset($i['poItemId']) ? (int) $i['poItemId'] : null,
                'drug_product_id' => isset($i['produkId']) ? (int) $i['produkId'] : null,
                'satuan' => $teks($i, 'satuan'),
                'nomor_batch' => mb_strtoupper(trim($i['nomorBatch'])),
                'tanggal_kedaluwarsa' => $i['tanggalKedaluwarsa'],
                'jumlah' => (int) $i['jumlah'],
                'harga_satuan' => isset($i['hargaSatuan']) ? number_format((float) $i['hargaSatuan'], 2, '.', '') : null,
            ], array_values($v['items'])),
        ];
    }

    public function posting(): bool
    {
        return (bool) $this->validated('posting', false);
    }
}
