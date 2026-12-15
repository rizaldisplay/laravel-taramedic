<?php

namespace App\Http\Requests\Pemasok;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;

/** GET /pemasok dan GET /pemasok/mapping (+ /ekspor). Kolom urut dibatasi per daftar. */
class ListPemasokRequest extends FormRequest
{
    public const URUT_PEMASOK = ['kode', 'nama', 'jenis', 'tempoHari', 'status'];

    public const URUT_MAPPING = ['produkNama', 'pemasokNama', 'hargaBeli', 'moq', 'status'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Supplier::class) ?? false;
    }

    public function rules(): array
    {
        $mapping = str_contains($this->path(), 'pemasok/mapping');

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
            'pemasokId' => ['nullable', 'integer'],
            'sort' => ['nullable', 'in:'.implode(',', $mapping ? self::URUT_MAPPING : self::URUT_PEMASOK)],
            'dir' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{search: ?string, status: ?string, pemasokId: ?int, sort: ?string, dir: string} */
    public function filter(): array
    {
        $v = $this->validated();

        return [
            'search' => isset($v['search']) && trim($v['search']) !== '' ? trim($v['search']) : null,
            'status' => $v['status'] ?? null,
            'pemasokId' => isset($v['pemasokId']) ? (int) $v['pemasokId'] : null,
            'sort' => $v['sort'] ?? null,
            'dir' => $v['dir'] ?? 'asc',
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
