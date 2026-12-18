<?php

namespace App\Http\Requests\FakturPemasok;

use App\Models\SupplierInvoice;
use App\Services\Pengadaan\UmurUtangPemasokService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /umur-utang-pemasok?search=&rentang=&page=&perPage= (hak lihat = hak lihat faktur pemasok). */
class ListUmurUtangRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', SupplierInvoice::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'rentang' => ['nullable', Rule::in(array_keys(UmurUtangPemasokService::RENTANG))],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{search: ?string, rentang: ?string} */
    public function filter(): array
    {
        $v = $this->validated();
        $search = isset($v['search']) ? trim((string) $v['search']) : '';

        return ['search' => $search !== '' ? $search : null, 'rentang' => $v['rentang'] ?? null];
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('perPage') ?? 20);
    }
}
