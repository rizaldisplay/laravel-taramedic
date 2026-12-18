<?php

namespace App\Http\Requests\PenerimaanBarang;

use App\Enums\Pengadaan\StatusPenerimaan;
use App\Models\GoodsReceipt;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /penerimaan-barang?search=&sumber=po|tanpa_po&status=&poId=&nomor=&page=&perPage= */
class ListPenerimaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', GoodsReceipt::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'sumber' => ['nullable', Rule::in(['po', 'tanpa_po'])],
            'status' => ['nullable', Rule::enum(StatusPenerimaan::class)],
            'poId' => ['nullable', 'integer'],
            'nomor' => ['nullable', 'string', 'max:30'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /** @return array{search: ?string, sumber: ?string, status: ?string, poId: ?int, nomor: ?string} */
    public function filter(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return [
            'search' => $teks('search'),
            'sumber' => $v['sumber'] ?? null,
            'status' => $v['status'] ?? null,
            'poId' => isset($v['poId']) ? (int) $v['poId'] : null,
            'nomor' => $teks('nomor'),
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
