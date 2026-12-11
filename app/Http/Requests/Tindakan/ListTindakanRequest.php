<?php

namespace App\Http\Requests\Tindakan;

use App\Enums\Tindakan\KategoriTindakan;
use App\Enums\Tindakan\StatusMappingTindakan;
use App\Models\Procedure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListTindakanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Procedure::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'kategori' => ['nullable', Rule::enum(KategoriTindakan::class)],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif'])],
            'mapping' => ['nullable', Rule::enum(StatusMappingTindakan::class)],
            // 'semua' = berlaku semua unit, angka = id poli.
            'scope' => ['nullable', 'regex:/^(semua|\d+)$/'],
            'urut' => ['nullable', Rule::in(['kode', 'nama', 'kategori', 'tarifUmum'])],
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
            'kategori' => $this->validated('kategori'),
            'status' => $this->validated('status'),
            'mapping' => $this->validated('mapping'),
            'scope' => $this->validated('scope'),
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
