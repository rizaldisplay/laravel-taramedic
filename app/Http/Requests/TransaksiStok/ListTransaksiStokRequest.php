<?php

namespace App\Http\Requests\TransaksiStok;

use App\Enums\Persediaan\JenisTransaksiStok;
use App\Enums\Persediaan\StatusDokumenStok;
use App\Models\StockDocument;
use App\Services\Persediaan\ItemPersediaanService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * GET /transaksi-stok?search=&status=&jenis=&area=&nomor=&persetujuan=0|1&page=&perPage=
 * GET /transaksi-stok/mutasi?area=&gudang=&search=&page=&perPage=
 * GET /transaksi-stok/lot?gudang=&area=&search=&perPage= (perPage s.d. 500 untuk memuat semua lot saat opname)
 * GET /transaksi-stok/produk?area=&search=
 */
class ListTransaksiStokRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', StockDocument::class) ?? false;
    }

    public function rules(): array
    {
        $lot = str_ends_with($this->path(), '/lot');

        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusDokumenStok::class)],
            'jenis' => ['nullable', Rule::enum(JenisTransaksiStok::class)],
            'area' => [$lot ? 'required' : 'nullable', Rule::in(array_keys(ItemPersediaanService::JENIS))],
            'gudang' => [$lot ? 'required' : 'nullable', 'string', 'max:100'],
            'nomor' => ['nullable', 'string', 'max:30'],
            'persetujuan' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:'.($lot ? 500 : 100)],
        ];
    }

    public function messages(): array
    {
        return ['area.required' => 'Area wajib dipilih.', 'gudang.required' => 'Gudang wajib dipilih.'];
    }

    public function teks(string $k): ?string
    {
        $v = $this->validated($k);

        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /** @return array{search: ?string, status: ?string, jenis: ?string, area: ?string, nomor: ?string, persetujuan: bool} */
    public function filter(): array
    {
        return [
            'search' => $this->teks('search'), 'status' => $this->teks('status'), 'jenis' => $this->teks('jenis'),
            'area' => $this->teks('area'), 'nomor' => $this->teks('nomor'), 'persetujuan' => (bool) $this->validated('persetujuan', false),
        ];
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(int $bawaan = 10): int
    {
        return (int) ($this->validated('perPage') ?? $bawaan);
    }
}
