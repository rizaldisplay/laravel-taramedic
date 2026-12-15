<?php

namespace App\Http\Requests\PerangkatPublik;

use App\Enums\PerangkatPublik\JenisPerangkatPublik;
use App\Enums\PerangkatPublik\StatusPerangkatPublik;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /perangkat-publik?q=&status=&jenis=&page=&limit= */
class ListPerangkatPublikRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('public-devices.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusPerangkatPublik::class)],
            'jenis' => ['nullable', Rule::enum(JenisPerangkatPublik::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function term(): string
    {
        return trim((string) $this->validated('q'));
    }

    public function filter(string $kunci): ?string
    {
        $v = $this->validated($kunci);

        return $v === null || $v === '' ? null : (string) $v;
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
