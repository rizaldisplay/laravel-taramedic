<?php

namespace App\Http\Requests\Diagnosis;

use App\Models\Icd10Code;
use Illuminate\Foundation\Http\FormRequest;

/** Impor batch dari workbook/CSV. Validasi per baris dilakukan service agar baris gagal dilaporkan. */
class ImportDiagnosisRequest extends FormRequest
{
    public const MAKS_BARIS = 1000;

    public function authorize(): bool
    {
        return $this->user()?->can('manage', Icd10Code::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAKS_BARIS],
            'rows.*' => ['array'],
            'rows.*.baris' => ['nullable', 'integer', 'min:1'],
            'rows.*.kode' => ['nullable', 'string', 'max:20'],
            'rows.*.terminologi' => ['nullable', 'string', 'max:20'],
            'rows.*.versi' => ['nullable', 'string', 'max:20'],
            'rows.*.diagnosis' => ['nullable', 'string', 'max:500'],
            'rows.*.definisi' => ['nullable', 'string', 'max:4000'],
            'rows.*.status' => ['nullable', 'string', 'max:20'],
        ];
    }
}
