<?php

namespace App\Http\Requests\UnitPoli;

use App\Models\Poli;
use App\Services\UnitPoli\UnitPoliKelolaService;
use Illuminate\Foundation\Http\FormRequest;

/** POST /unit-poli/import { rows: [{kode, nama, jenis, deskripsi, untuk_antrean, status}] } (frontend sudah mengurai CSV). */
class ImporUnitPoliRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Poli::class) ?? false;
    }

    public function rules(): array
    {
        $teks = ['nullable', 'string', 'max:255'];

        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.UnitPoliKelolaService::MAKS_BARIS],
            'rows.*' => ['array'],
            'rows.*.baris' => ['nullable', 'integer', 'min:2'],
            ...collect(UnitPoliKelolaService::KOLOM)->mapWithKeys(fn ($k) => ["rows.*.$k" => $teks])->all(),
        ];
    }

    public function messages(): array
    {
        return [
            'rows.required' => 'File tidak berisi baris data.',
            'rows.max' => 'Maksimal '.UnitPoliKelolaService::MAKS_BARIS.' baris per impor.',
        ];
    }

    /** @return list<array<string, mixed>> */
    public function baris(): array
    {
        return array_values($this->validated('rows'));
    }
}
