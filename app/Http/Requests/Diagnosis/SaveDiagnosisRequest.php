<?php

namespace App\Http\Requests\Diagnosis;

use App\Enums\Diagnosis\StatusMapping;
use App\Models\Icd10Code;
use App\Support\Terminology\Icd10;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tambah/ubah diagnosis. Kode, terminologi, dan versi adalah identitas (dirujuk rekam medis):
 * tidak bisa diubah setelah dibuat.
 */
class SaveDiagnosisRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Icd10Code::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('kode')) {
            $this->merge(['kode' => Icd10::normalize($this->input('kode'))]);
        }
    }

    public function rules(): array
    {
        $baru = $this->route('diagnosis') === null;
        $identitas = $baru ? 'required' : 'prohibited';

        return [
            'kode' => [$identitas, 'string', 'max:12', function (string $attr, mixed $v, Closure $fail) {
                if (! Icd10::isValid((string) $v)) {
                    $fail('Format kode ICD-10 tidak valid (contoh: A00 atau A00.0).');
                }
            }],
            'terminologi' => [$identitas, Rule::in(Icd10::TERMINOLOGI)],
            'versi' => [$identitas, 'string', 'regex:'.Icd10::POLA_VERSI],
            'diagnosis' => ['required', 'string', 'max:255'],
            'definisi' => ['nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(['aktif', 'nonaktif'])],
            'mappingStatus' => ['sometimes', Rule::enum(StatusMapping::class)],
        ];
    }

    public function attributes(): array
    {
        return ['kode' => 'kode ICD-10', 'diagnosis' => 'nama diagnosis', 'mappingStatus' => 'status mapping'];
    }
}
