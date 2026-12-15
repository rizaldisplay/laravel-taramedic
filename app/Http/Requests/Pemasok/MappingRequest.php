<?php

namespace App\Http\Requests\Pemasok;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /pemasok/mapping dan PUT /pemasok/mapping/{mapping}.
 * Aturan pemasok/produk aktif, satuan produk, dan duplikat diperiksa di SupplierProductService.
 */
class MappingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Supplier::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('satuan'))) {
            $this->merge(['satuan' => trim($this->input('satuan'))]);
        }
    }

    public function rules(): array
    {
        return [
            'pemasokId' => ['required', 'integer', Rule::exists('suppliers', 'id')],
            'produkId' => ['required', 'integer', Rule::exists('drug_products', 'id')],
            'satuan' => ['required', 'string', 'max:30'],
            'hargaBeli' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'moq' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'leadTimeHari' => ['nullable', 'integer', 'min:0', 'max:365'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
        ];
    }

    public function attributes(): array
    {
        return ['pemasokId' => 'Pemasok', 'produkId' => 'Produk', 'satuan' => 'Satuan', 'hargaBeli' => 'Harga beli',
            'moq' => 'MOQ', 'leadTimeHari' => 'Lead time', 'status' => 'Status'];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'exists' => ':attribute tidak ditemukan.',
            'numeric' => ':attribute harus berupa angka.',
            'integer' => ':attribute harus berupa angka bulat.',
            'min' => ':attribute minimal :min.',
            'max' => ':attribute maksimal :max.',
            'in' => ':attribute tidak valid.',
        ];
    }

    /** @return array{supplier_id: int, drug_product_id: int, satuan: string, harga_beli: string, moq: int, lead_time_hari: ?int, is_active: ?bool} */
    public function kolom(): array
    {
        $v = $this->validated();

        return [
            'supplier_id' => (int) $v['pemasokId'],
            'drug_product_id' => (int) $v['produkId'],
            'satuan' => $v['satuan'],
            'harga_beli' => number_format((float) $v['hargaBeli'], 2, '.', ''),
            'moq' => (int) ($v['moq'] ?? 0),
            'lead_time_hari' => isset($v['leadTimeHari']) ? (int) $v['leadTimeHari'] : null,
            'is_active' => isset($v['status']) ? $v['status'] === 'aktif' : null,
        ];
    }
}
