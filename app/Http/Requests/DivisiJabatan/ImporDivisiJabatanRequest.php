<?php

namespace App\Http\Requests\DivisiJabatan;

use App\Models\SdmkReference;
use Illuminate\Foundation\Http\FormRequest;

/** POST /divisi-jabatan/{jenis}/impor { rows: [{baris?, kode?, nama_divisi|nama_jabatan, ...}] } maks 500 baris. */
class ImporDivisiJabatanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SdmkReference::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:500'],
            'rows.*' => ['array'],
            'rows.*.*' => ['nullable', fn (string $a, mixed $v, \Closure $fail) => is_scalar($v) && mb_strlen((string) $v) <= 255 ? null : $fail('Isi sel harus teks maksimal 255 karakter.')],
        ];
    }

    public function messages(): array
    {
        return [
            'rows.required' => 'Berkas tidak berisi baris data.',
            'rows.max' => 'Maksimal 500 baris per impor.',
        ];
    }

    /** @return list<array<string, mixed>> */
    public function baris(): array
    {
        return array_values($this->validated('rows'));
    }
}
