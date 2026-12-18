<?php

namespace App\Http\Requests\PesananPembelian;

use App\Models\PurchaseOrder;
use App\Models\Warehouse;
use App\Rules\GudangAktif;
use App\Services\Pengadaan\PesananPembelianService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /pesanan-pembelian dan PUT /pesanan-pembelian/{id} (hanya draf; hak per objek dicek di controller).
 * Body: pemasokId, gudang, tanggalDiharapkan? (Y-m-d), catatan?, diskon, ppn (Rp),
 *       items[{produkId, satuan, hargaSatuan, jumlah}], permintaanId? & ajukan? (POST saja).
 */
class PesananRequest extends FormRequest
{
    private const UANG = ['required', 'numeric', 'min:0', 'max:9999999999999', 'decimal:0,2'];

    public function authorize(): bool
    {
        return $this->user()?->can('create', PurchaseOrder::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'pemasokId' => ['required', 'integer'],
            'gudang' => ['required', 'string', 'max:100', new GudangAktif($this->route('pesanan')?->gudang)],
            'tanggalDiharapkan' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'diskon' => self::UANG,
            'ppn' => self::UANG,
            'permintaanId' => ['nullable', 'integer'],
            'items' => ['required', 'array', 'min:1', 'max:'.PesananPembelianService::MAKS_ITEM],
            'items.*.produkId' => ['required', 'integer'],
            'items.*.satuan' => ['required', 'string', 'max:30'],
            'items.*.hargaSatuan' => self::UANG,
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:1000000'],
            'ajukan' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'pemasokId.required' => 'Pilih pemasok.',
            'gudang.required' => 'Gudang tujuan wajib diisi.',
            'tanggalDiharapkan.date_format' => 'Format tanggal tidak valid.',
            'tanggalDiharapkan.after_or_equal' => 'Tanggal diharapkan tidak boleh sebelum hari ini.',
            'diskon.required' => 'Isi diskon (0 bila tidak ada).',
            'diskon.min' => 'Diskon tidak boleh negatif.',
            'diskon.decimal' => 'Diskon maksimal 2 angka desimal.',
            'ppn.required' => 'Isi PPN (0 bila tidak ada).',
            'ppn.min' => 'PPN tidak boleh negatif.',
            'ppn.decimal' => 'PPN maksimal 2 angka desimal.',
            'items.required' => 'Tambahkan minimal satu item.',
            'items.min' => 'Tambahkan minimal satu item.',
            'items.max' => 'Maksimal '.PesananPembelianService::MAKS_ITEM.' item per PO.',
            'items.*.produkId.required' => 'Pilih produk.',
            'items.*.satuan.required' => 'Pilih satuan.',
            'items.*.hargaSatuan.required' => 'Isi harga satuan.',
            'items.*.hargaSatuan.min' => 'Harga tidak boleh negatif.',
            'items.*.hargaSatuan.decimal' => 'Harga maksimal 2 angka desimal.',
            'items.*.jumlah.required' => 'Isi jumlah.',
            'items.*.jumlah.integer' => 'Jumlah harus bilangan bulat.',
            'items.*.jumlah.min' => 'Jumlah minimal 1.',
        ];
    }

    /** @return array<string, mixed> kolom purchase_orders + items */
    public function kolom(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;
        $uang = fn ($x) => number_format((float) $x, 2, '.', '');

        return [
            'supplier_id' => (int) $v['pemasokId'],
            'gudang' => Warehouse::namaKanonik($v['gudang']),
            'tanggal_diharapkan' => $teks('tanggalDiharapkan'),
            'catatan' => $teks('catatan'),
            'diskon' => $uang($v['diskon']),
            'ppn' => $uang($v['ppn']),
            'procurement_request_id' => isset($v['permintaanId']) ? (int) $v['permintaanId'] : null,
            'items' => array_map(fn ($i) => [
                'drug_product_id' => (int) $i['produkId'], 'satuan' => trim($i['satuan']),
                'harga_satuan' => $uang($i['hargaSatuan']), 'jumlah_dipesan' => (int) $i['jumlah'],
            ], array_values($v['items'])),
        ];
    }

    public function ajukan(): bool
    {
        return (bool) $this->validated('ajukan', false);
    }
}
