<?php

namespace App\Http\Requests\Pengguna;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /pengguna?q=&status=aktif|nonaktif|semua&page=&limit= */
class ListPenggunaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', User::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif', 'semua'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function attributes(): array
    {
        return ['q' => 'pencarian', 'limit' => 'jumlah per halaman'];
    }

    public function term(): string
    {
        return trim((string) $this->validated('q'));
    }

    public function statusFilter(): string
    {
        return $this->validated('status') ?? 'aktif';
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
