<?php

namespace App\Http\Requests\Tindakan;

use App\Models\Procedure;
use Illuminate\Foundation\Http\FormRequest;

/** Impor batch CSV. Validasi per baris di service agar baris gagal dilaporkan. */
class ImportTindakanRequest extends FormRequest
{
    public const MAKS_BARIS = 500;

    public function authorize(): bool
    {
        return $this->user()?->can('manage', Procedure::class) ?? false;
    }

    public function rules(): array
    {
        $teks = ['nullable', 'string', 'max:2000'];

        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAKS_BARIS],
            'rows.*' => ['array'],
            'rows.*.baris' => ['nullable', 'integer', 'min:1'],
            ...collect(['kode', 'nama', 'kategori', 'unitScope', 'profesi', 'icd9cm', 'icd9cmDisplay', 'kptl', 'snomed', 'tarifUmum', 'tarifBpjs', 'status', 'ringkasan'])
                ->mapWithKeys(fn (string $k) => ["rows.*.$k" => $teks])->all(),
        ];
    }
}
