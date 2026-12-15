<?php

namespace App\Http\Requests\Farmasi;

use App\Enums\Farmasi\JenisPajak;
use App\Enums\Farmasi\PerlakuanPajak;
use App\Enums\Farmasi\StatusTarifFarmasi;
use App\Enums\Patient\Penjamin;
use App\Models\PharmacyReference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST/PUT /master-farmasi/tarif. Tarif internal (invoice), bukan nilai klaim penjamin. */
class SaveTarifFarmasiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', PharmacyReference::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['satuan', 'sumber', 'catatan', 'berlakuSampai'] as $k) {
            if (is_string($this->input($k))) {
                $merge[$k] = trim($this->input($k)) === '' ? null : trim($this->input($k));
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        return [
            'produkId' => ['required', 'integer', Rule::exists('drug_products', 'id')],
            'penjamin' => ['required', Rule::enum(Penjamin::class)],
            'satuan' => ['required', 'string', 'max:30'],
            'tarif' => ['required', 'integer', 'between:1,1000000000'],
            'diskonPersen' => ['nullable', 'numeric', 'between:0,100'],
            'pajakPersen' => ['nullable', 'numeric', 'between:0,100'],
            'jenisPajak' => ['nullable', Rule::enum(JenisPajak::class)],
            'perlakuanPajak' => ['nullable', Rule::enum(PerlakuanPajak::class)],
            'berlakuMulai' => ['required', 'date_format:Y-m-d'],
            'berlakuSampai' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:berlakuMulai'],
            'sumber' => ['nullable', 'string', 'max:100'],
            'catatan' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(StatusTarifFarmasi::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'tarif.between' => 'Harga jual harus lebih dari 0.',
            'between' => ':attribute harus antara :min dan :max.',
            'date_format' => ':attribute harus berformat YYYY-MM-DD.',
            'berlakuSampai.after_or_equal' => 'Berlaku sampai tidak boleh sebelum berlaku mulai.',
            'exists' => ':attribute tidak ditemukan.',
            'enum' => ':attribute tidak valid.',
        ];
    }

    public function attributes(): array
    {
        return [
            'produkId' => 'Produk', 'penjamin' => 'Penjamin', 'satuan' => 'Satuan', 'tarif' => 'Harga jual',
            'diskonPersen' => 'Diskon', 'pajakPersen' => 'Pajak', 'berlakuMulai' => 'Berlaku mulai',
            'berlakuSampai' => 'Berlaku sampai',
        ];
    }

    /** @return array<string, mixed> kolom drug_prices */
    public function toAttributes(): array
    {
        return self::atributDari($this->validated());
    }

    /**
     * @param  array<string, mixed>  $v  data tervalidasi (bentuk payload API)
     * @return array<string, mixed>
     */
    public static function atributDari(array $v): array
    {
        return [
            'drug_product_id' => (int) $v['produkId'],
            'penjamin' => $v['penjamin'],
            'satuan' => $v['satuan'],
            'tarif' => (int) $v['tarif'],
            'diskon_persen' => $v['diskonPersen'] ?? 0,
            'pajak_persen' => $v['pajakPersen'] ?? 0,
            'jenis_pajak' => $v['jenisPajak'] ?? JenisPajak::None->value,
            'perlakuan_pajak' => $v['perlakuanPajak'] ?? PerlakuanPajak::DiLuarPendapatan->value,
            'berlaku_mulai' => $v['berlakuMulai'],
            'berlaku_sampai' => $v['berlakuSampai'] ?? null,
            'sumber' => $v['sumber'] ?? null,
            'catatan' => $v['catatan'] ?? null,
        ];
    }

    public function status(): StatusTarifFarmasi
    {
        return StatusTarifFarmasi::tryFrom((string) $this->validated('status')) ?? StatusTarifFarmasi::Aktif;
    }
}
