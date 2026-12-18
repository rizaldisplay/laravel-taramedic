<?php

namespace App\Http\Requests\ItemPersediaan;

use App\Enums\Farmasi\KelasProduk;
use App\Models\StockLot;
use App\Services\Persediaan\ItemPersediaanService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /item-persediaan?jenis=obat|alkes_bmhp&kelas=&search=&status=aktif|nonaktif&page=&perPage= */
class ListItemPersediaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', StockLot::class) ?? false;
    }

    public function rules(): array
    {
        $jenis = $this->input('jenis');
        $kelasBoleh = is_string($jenis) && isset(ItemPersediaanService::JENIS[$jenis])
            ? array_map(fn (KelasProduk $k) => $k->value, ItemPersediaanService::JENIS[$jenis]) : [];

        return [
            'jenis' => ['required', Rule::in(array_keys(ItemPersediaanService::JENIS))],
            'kelas' => ['nullable', Rule::in($kelasBoleh)],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{jenis: string, kelas: ?string, search: ?string, status: ?string} */
    public function filter(): array
    {
        $v = $this->validated();

        return [
            'jenis' => $v['jenis'],
            'kelas' => $v['kelas'] ?? null,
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
