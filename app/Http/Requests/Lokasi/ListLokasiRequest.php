<?php

namespace App\Http\Requests\Lokasi;

use App\Enums\Masterdata\Lokasi\StatusLokasi;
use App\Enums\Masterdata\Lokasi\TipeLokasi;
use App\Models\ServiceLocation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListLokasiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', ServiceLocation::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusLokasi::class)],
            'tipe' => ['nullable', Rule::enum(TipeLokasi::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('perPage') ?? 10);
    }
}
