<?php

namespace App\Http\Requests\PermintaanPengadaan;

use App\Enums\Pengadaan\PrioritasPermintaan;
use App\Models\ProcurementRequest;
use App\Models\Warehouse;
use App\Rules\GudangAktif;
use App\Services\Pengadaan\PermintaanPengadaanService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /permintaan-pengadaan dan PUT /permintaan-pengadaan/{id} (hanya draf; hak per objek dicek di controller).
 * Body: gudang, dibutuhkanUntuk?, prioritas, dibutuhkanPada? (Y-m-d), pemasokId?, catatan?,
 *       items[{produkId, satuan, jumlah}], ajukan? (POST saja: simpan lalu langsung ajukan).
 */
class PermintaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ProcurementRequest::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'gudang' => ['required', 'string', 'max:100', new GudangAktif($this->route('permintaan')?->gudang)],
            'dibutuhkanUntuk' => ['nullable', 'string', 'max:150'],
            'prioritas' => ['required', Rule::enum(PrioritasPermintaan::class)],
            'dibutuhkanPada' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'pemasokId' => ['nullable', 'integer'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:'.PermintaanPengadaanService::MAKS_ITEM],
            'items.*.produkId' => ['required', 'integer'],
            'items.*.satuan' => ['required', 'string', 'max:30'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:1000000'],
            'ajukan' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'gudang.required' => 'Gudang tujuan wajib diisi.',
            'prioritas.required' => 'Pilih prioritas.',
            'prioritas.enum' => 'Prioritas tidak dikenal.',
            'dibutuhkanPada.date_format' => 'Format tanggal dibutuhkan tidak valid.',
            'dibutuhkanPada.after_or_equal' => 'Tanggal dibutuhkan tidak boleh sebelum hari ini.',
            'items.required' => 'Tambahkan minimal satu item.',
            'items.min' => 'Tambahkan minimal satu item.',
            'items.max' => 'Maksimal '.PermintaanPengadaanService::MAKS_ITEM.' item per permintaan.',
            'items.*.produkId.required' => 'Pilih produk.',
            'items.*.satuan.required' => 'Pilih satuan.',
            'items.*.jumlah.required' => 'Isi jumlah.',
            'items.*.jumlah.integer' => 'Jumlah harus bilangan bulat.',
            'items.*.jumlah.min' => 'Jumlah minimal 1.',
        ];
    }

    /** @return array<string, mixed> kolom procurement_requests + items */
    public function kolom(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return [
            'gudang' => Warehouse::namaKanonik($v['gudang']),
            'dibutuhkan_untuk' => $teks('dibutuhkanUntuk'),
            'prioritas' => $v['prioritas'],
            'dibutuhkan_pada' => $teks('dibutuhkanPada'),
            'supplier_id' => isset($v['pemasokId']) ? (int) $v['pemasokId'] : null,
            'catatan' => $teks('catatan'),
            'items' => array_map(fn ($i) => [
                'drug_product_id' => (int) $i['produkId'], 'satuan' => trim($i['satuan']), 'jumlah_diminta' => (int) $i['jumlah'],
            ], array_values($v['items'])),
        ];
    }

    public function ajukan(): bool
    {
        return (bool) $this->validated('ajukan', false);
    }
}
