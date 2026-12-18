<?php

namespace App\Http\Requests\AlatReusable;

use App\Enums\Persediaan\StatusAlat;
use App\Models\MedicalAsset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /alat-reusable?search=&status=&kalibrasi=jatuh_tempo&page=&perPage= */
class ListAlatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', MedicalAsset::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusAlat::class)],
            'kalibrasi' => ['nullable', Rule::in(['jatuh_tempo'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{search: ?string, status: ?string, kalibrasi: ?string} */
    public function filter(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return ['search' => $teks('search'), 'status' => $teks('status'), 'kalibrasi' => $teks('kalibrasi')];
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
