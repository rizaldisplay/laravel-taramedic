<?php

namespace App\Http\Requests\PenerimaanBarang;

use Illuminate\Foundation\Http\FormRequest;

/** POST /penerimaan-barang/{id}/batalkan {alasan}. Hak per objek dicek di controller (policy manage). */
class BatalPenerimaanRequest extends FormRequest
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
            'alasan.required' => 'Tuliskan alasan membatalkan draft penerimaan.',
            'alasan.min' => 'Alasan minimal 3 karakter.',
        ];
    }

    public function alasan(): string
    {
        return trim((string) $this->validated('alasan'));
    }
}
