<?php

namespace App\Http\Requests\Laboratorium;

use App\Models\LabTest;
use Illuminate\Foundation\Http\FormRequest;

/** Impor batch CSV. Validasi per baris di service agar baris gagal dilaporkan. */
class ImportPemeriksaanLabRequest extends FormRequest
{
    public const MAKS_BARIS = 500;

    public function authorize(): bool
    {
        return $this->user()?->can('manage', LabTest::class) ?? false;
    }

    public function rules(): array
    {
        $teks = ['nullable', 'string', 'max:2000'];

        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAKS_BARIS],
            'rows.*' => ['array'],
            'rows.*.baris' => ['nullable', 'integer', 'min:1'],
            ...collect(['kode', 'nama', 'kategori', 'spesimen', 'jenisHasil', 'metode', 'waktuMenit', 'permintaanDokter', 'status', 'loinc', 'loincDisplay', 'satuan'])
                ->mapWithKeys(fn (string $k) => ["rows.*.$k" => $teks])->all(),
        ];
    }
}
