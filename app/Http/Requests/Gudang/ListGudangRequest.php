<?php

namespace App\Http\Requests\Gudang;

use App\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;

/** GET /gudang?search=&status=aktif|nonaktif&page=&perPage= (status kosong = semua). */
class ListGudangRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Warehouse::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{search: ?string, status: ?string} */
    public function filter(): array
    {
        $v = $this->validated();

        return [
            'search' => isset($v['search']) && trim($v['search']) !== '' ? trim($v['search']) : null,
            'status' => $v['status'] ?? null,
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
