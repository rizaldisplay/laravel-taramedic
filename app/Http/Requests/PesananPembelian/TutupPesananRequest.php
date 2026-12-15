<?php

namespace App\Http\Requests\PesananPembelian;

use Illuminate\Foundation\Http\FormRequest;

/** POST /pesanan-pembelian/{id}/tutup {alasan}. Hak dicek di controller (policy close). */
class TutupPesananRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return ['alasan' => ['required', 'string', 'min:3', 'max:500']];
    }

    public function messages(): array
    {
        return [
            'alasan.required' => 'Tuliskan alasan menutup PO.',
            'alasan.min' => 'Alasan minimal 3 karakter.',
        ];
    }
}
