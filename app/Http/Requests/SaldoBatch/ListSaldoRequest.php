<?php

namespace App\Http\Requests\SaldoBatch;

use App\Models\StockLot;
use Illuminate\Foundation\Http\FormRequest;

/** GET /saldo-batch?search=&gudang=&saldoNol=0|1&page=&perPage= dan GET /saldo-batch/reservasi?page=&perPage= */
class ListSaldoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', StockLot::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'gudang' => ['nullable', 'string', 'max:100'],
            'saldoNol' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** @return array{search: ?string, gudang: ?string, saldoNol: bool} */
    public function filter(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim($v[$k]) !== '' ? trim($v[$k]) : null;

        return ['search' => $teks('search'), 'gudang' => $teks('gudang'), 'saldoNol' => (bool) ($v['saldoNol'] ?? false)];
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
