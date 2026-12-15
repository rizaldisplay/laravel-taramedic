<?php

namespace App\Http\Requests\PesananPembelian;

use App\Enums\Pengadaan\StatusPesanan;
use App\Models\PurchaseOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /pesanan-pembelian?search=&status=&pemasokId=&nomor=&page=&perPage= */
class ListPesananRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', PurchaseOrder::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusPesanan::class)],
            'pemasokId' => ['nullable', 'integer'],
            'nomor' => ['nullable', 'string', 'max:30'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /** @return array{search: ?string, status: ?string, pemasokId: ?int, nomor: ?string} */
    public function filter(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return [
            'search' => $teks('search'),
            'status' => $v['status'] ?? null,
            'pemasokId' => isset($v['pemasokId']) ? (int) $v['pemasokId'] : null,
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
