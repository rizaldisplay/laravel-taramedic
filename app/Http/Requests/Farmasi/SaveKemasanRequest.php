<?php

namespace App\Http\Requests\Farmasi;

use App\Models\PharmacyReference;
use Illuminate\Foundation\Http\FormRequest;

/** POST /master-farmasi/produk/{produk}/kemasan */
class SaveKemasanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', PharmacyReference::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('satuan'))) {
            $this->merge(['satuan' => trim($this->input('satuan'))]);
        }
        $kode = is_string($this->input('kode')) && trim($this->input('kode')) !== ''
            ? $this->input('kode')
            : (is_string($this->input('satuan')) ? $this->input('satuan') : null);
        if ($kode !== null) {
            $this->merge(['kode' => preg_replace('/\s+/', '-', strtoupper(trim($kode)))]);
        }
    }

    public function rules(): array
    {
        return [
            'satuan' => ['required', 'string', 'max:30'],
            'kode' => ['required', 'regex:/^[A-Z0-9][A-Z0-9-]{0,29}$/'],
            'isi' => ['required', 'integer', 'between:1,100000'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'kode.regex' => 'Kode kemasan hanya huruf besar, angka, dan tanda hubung.',
            'isi.between' => 'Isi per kemasan harus 1 sampai 100.000.',
            'isi.integer' => 'Isi per kemasan harus bilangan bulat.',
        ];
    }

    public function attributes(): array
    {
        return ['satuan' => 'Satuan kemasan', 'isi' => 'Isi per kemasan'];
    }
}
