<?php

namespace App\Http\Requests\Lokasi;

use App\Models\ServiceLocation;
use App\Services\Lokasi\LokasiPelayananKelolaService;
use Illuminate\Foundation\Http\FormRequest;

/** POST /lokasi-pelayanan/import { rows: [{kode, nama, tipe, induk_kode, poli_kode, deskripsi, status}] } (frontend sudah mengurai CSV). */
class ImporLokasiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ServiceLocation::class) ?? false;
    }

    public function rules(): array
    {
        $teks = ['nullable', 'string', 'max:255'];

        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.LokasiPelayananKelolaService::MAKS_BARIS],
            'rows.*' => ['array'],
            'rows.*.baris' => ['nullable', 'integer', 'min:2'],
            ...collect(LokasiPelayananKelolaService::KOLOM)->mapWithKeys(fn ($k) => ["rows.*.$k" => $teks])->all(),
        ];
    }

    public function messages(): array
    {
        return [
            'rows.required' => 'File tidak berisi baris data.',
            'rows.max' => 'Maksimal '.LokasiPelayananKelolaService::MAKS_BARIS.' baris per impor.',
        ];
    }

    /** @return list<array<string, mixed>> */
    public function baris(): array
    {
        return array_values($this->validated('rows'));
    }
}
