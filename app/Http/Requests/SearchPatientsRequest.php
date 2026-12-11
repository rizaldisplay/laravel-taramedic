<?php

namespace App\Http\Requests;

use App\Enums\Patient\JenisKelamin;
use App\Models\Patient;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchPatientsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Patient::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'query' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,50'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif'])],
            'jenisKelamin' => ['nullable', Rule::enum(JenisKelamin::class)],
            'satusehat' => ['nullable', Rule::in(['terhubung', 'belum'])],
            'usia' => ['nullable', Rule::in(['anak', 'dewasa', 'lansia'])],
            'urut' => ['nullable', Rule::in(['terbaru', 'terlama', 'nama', 'nama_desc', 'no_rm'])],
        ];
    }

    public function term(): string
    {
        return trim((string) $this->validated('query'));
    }

    /**
     * @return array{status: ?string, jenisKelamin: ?string, satusehat: ?string, usia: ?string, urut: ?string}
     */
    public function filters(): array
    {
        return [
            'status' => $this->validated('status'),
            'jenisKelamin' => $this->validated('jenisKelamin'),
            'satusehat' => $this->validated('satusehat'),
            'usia' => $this->validated('usia'),
            'urut' => $this->validated('urut'),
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
