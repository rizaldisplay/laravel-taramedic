<?php

namespace App\Http\Requests\ReturPemasok;

use App\Models\SupplierReturn;
use App\Services\Pengadaan\ReturPemasokService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /retur-pemasok dan PUT /retur-pemasok/{id} (hanya draft; hak per objek dicek di controller).
 * Body: penerimaanId, catatan?, items[{penerimaanItemId, jumlah, alasan}], ajukan? (POST saja).
 */
class ReturRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SupplierReturn::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'penerimaanId' => ['required', 'integer'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:'.ReturPemasokService::MAKS_ITEM],
            'items.*.penerimaanItemId' => ['required', 'integer'],
            'items.*.jumlah' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.alasan' => ['required', 'string', 'min:3', 'max:255'],
            'ajukan' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'penerimaanId.required' => 'Pilih penerimaan (GR) asal barang.',
            'items.required' => 'Tambahkan minimal satu batch.',
            'items.min' => 'Tambahkan minimal satu batch.',
            'items.max' => 'Maksimal '.ReturPemasokService::MAKS_ITEM.' batch per retur.',
            'items.*.penerimaanItemId.required' => 'Pilih batch.',
            'items.*.jumlah.required' => 'Isi jumlah retur.',
            'items.*.jumlah.integer' => 'Jumlah harus bilangan bulat.',
            'items.*.jumlah.min' => 'Jumlah minimal 1.',
            'items.*.alasan.required' => 'Tuliskan alasan retur.',
            'items.*.alasan.min' => 'Alasan minimal 3 karakter.',
        ];
    }

    /** @return array{goods_receipt_id: int, catatan: ?string, items: list<array{goods_receipt_item_id: int, jumlah: int, alasan: string}>} */
    public function kolom(): array
    {
        $v = $this->validated();
        $catatan = isset($v['catatan']) ? trim((string) $v['catatan']) : '';

        return [
            'goods_receipt_id' => (int) $v['penerimaanId'],
            'catatan' => $catatan !== '' ? $catatan : null,
            'items' => array_map(fn ($i) => [
                'goods_receipt_item_id' => (int) $i['penerimaanItemId'],
                'jumlah' => (int) $i['jumlah'],
                'alasan' => trim($i['alasan']),
            ], array_values($v['items'])),
        ];
    }

    public function ajukan(): bool
    {
        return (bool) $this->validated('ajukan', false);
    }
}
