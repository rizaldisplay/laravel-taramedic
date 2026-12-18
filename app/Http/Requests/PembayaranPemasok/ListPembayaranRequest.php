<?php

namespace App\Http\Requests\PembayaranPemasok;

use App\Enums\Pengadaan\StatusPembayaran;
use App\Models\SupplierPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /pembayaran-pemasok?search=&status=&nomor=&page=&perPage= */
class ListPembayaranRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', SupplierPayment::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusPembayaran::class)],
            'nomor' => ['nullable', 'string', 'max:30'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /** @return array{search: ?string, status: ?string, nomor: ?string} */
    public function filter(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return ['search' => $teks('search'), 'status' => $v['status'] ?? null, 'nomor' => $teks('nomor')];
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
