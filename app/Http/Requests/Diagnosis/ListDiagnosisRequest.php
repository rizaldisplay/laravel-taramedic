<?php

namespace App\Http\Requests\Diagnosis;

use App\Enums\Diagnosis\StatusMapping;
use App\Models\Icd10Code;
use App\Support\Terminology\Icd10;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListDiagnosisRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Icd10Code::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif'])],
            'terminologi' => ['nullable', Rule::in(Icd10::TERMINOLOGI)],
            'mapping' => ['nullable', Rule::enum(StatusMapping::class)],
            'urut' => ['nullable', Rule::in(['kode', 'diagnosis', 'diperbarui'])],
            'arah' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    /** @return array{q: string, status: ?string, terminologi: ?string, mapping: ?string, urut: string, arah: string} */
    public function filters(): array
    {
        return [
            'q' => trim((string) $this->validated('q')),
            'status' => $this->validated('status'),
            'terminologi' => $this->validated('terminologi'),
            'mapping' => $this->validated('mapping'),
            'urut' => $this->validated('urut') ?? 'kode',
            'arah' => $this->validated('arah') ?? 'asc',
        ];
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('limit') ?? 10);
    }
}
