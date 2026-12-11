<?php

namespace App\Http\Requests\Laboratorium;

use App\Enums\Laboratorium\StatusPemetaanLoinc;
use App\Models\LabTest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListPemeriksaanLabRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', LabTest::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif'])],
            'kategori' => ['nullable', 'integer', 'min:1'],
            'loinc' => ['nullable', Rule::enum(StatusPemetaanLoinc::class)],
            'tampil' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        $f = [
            'q' => trim((string) $this->validated('q')),
            'status' => $this->validated('status'),
            'kategori' => $this->validated('kategori') ? (int) $this->validated('kategori') : null,
            'loinc' => $this->validated('loinc'),
        ];
        if ($this->validated('tampil') !== null) {
            $f['tampil'] = $this->boolean('tampil');
        }

        return $f;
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
