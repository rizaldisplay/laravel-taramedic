<?php

namespace App\Http\Requests\Radiologi;

use App\Enums\Radiologi\JenisReferensi;
use App\Models\RadiologyExam;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMasterRadiologiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', RadiologyExam::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'jenis' => [$this->routeIs('*.referensi.index') ? 'required' : 'prohibited', Rule::enum(JenisReferensi::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif'])],
            'satusehat' => ['nullable', Rule::in(['siap', 'perlu_dilengkapi'])],
            'modalitasId' => ['nullable', 'integer'],
            'kategoriId' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function term(): string
    {
        return trim((string) $this->validated('q'));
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
