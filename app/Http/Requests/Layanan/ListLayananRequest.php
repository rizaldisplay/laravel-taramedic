<?php

namespace App\Http\Requests\Layanan;

use App\Models\ClinicService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListLayananRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', ClinicService::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif'])],
            'urut' => ['nullable', Rule::in(['kode', 'nama', 'tarifUmum', 'status'])],
            'arah' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        return [
            'q' => trim((string) $this->validated('q')),
            'status' => $this->validated('status'),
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
        return (int) ($this->validated('limit') ?? 20);
    }
}
