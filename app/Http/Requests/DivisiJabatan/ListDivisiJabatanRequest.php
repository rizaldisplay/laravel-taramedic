<?php

namespace App\Http\Requests\DivisiJabatan;

use App\Models\SdmkReference;
use Illuminate\Foundation\Http\FormRequest;

/** GET /divisi-jabatan/{jenis} dan /ekspor. */
class ListDivisiJabatanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', SdmkReference::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
            'divisiId' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{search: ?string, status: ?string, divisiId: ?int} */
    public function filter(): array
    {
        $v = $this->validated();

        return [
            'search' => isset($v['search']) ? trim($v['search']) : null,
            'status' => $v['status'] ?? null,
            'divisiId' => isset($v['divisiId']) ? (int) $v['divisiId'] : null,
        ];
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('perPage') ?? 5);
    }
}
