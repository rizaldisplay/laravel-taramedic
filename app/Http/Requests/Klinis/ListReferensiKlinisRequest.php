<?php

namespace App\Http\Requests\Klinis;

use App\Enums\Klinis\KelompokReferensiKlinis;
use App\Models\ClinicalReference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListReferensiKlinisRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', ClinicalReference::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'kelompok' => ['nullable', Rule::enum(KelompokReferensiKlinis::class)],
            'urut' => ['nullable', Rule::in(['nama', 'kelompok', 'kode'])],
            'arah' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    /** @return array{q: string, kelompok: ?string, urut: string, arah: string} */
    public function filters(): array
    {
        return [
            'q' => trim((string) $this->validated('q')),
            'kelompok' => $this->validated('kelompok'),
            'urut' => $this->validated('urut') ?? 'nama',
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
