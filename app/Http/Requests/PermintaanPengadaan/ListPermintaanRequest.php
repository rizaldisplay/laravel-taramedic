<?php

namespace App\Http\Requests\PermintaanPengadaan;

use App\Enums\Pengadaan\PrioritasPermintaan;
use App\Enums\Pengadaan\StatusPermintaan;
use App\Models\ProcurementRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /permintaan-pengadaan?search=&status=&prioritas=&nomor=&milikSaya=&page=&perPage= */
class ListPermintaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', ProcurementRequest::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusPermintaan::class)],
            'prioritas' => ['nullable', Rule::enum(PrioritasPermintaan::class)],
            'nomor' => ['nullable', 'string', 'max:30'],
            'milikSaya' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /** @return array{search: ?string, status: ?string, prioritas: ?string, nomor: ?string, milikSaya: bool} */
    public function filter(): array
    {
        $v = $this->validated();
        $teks = fn (string $k) => isset($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : null;

        return [
            'search' => $teks('search'),
            'status' => $v['status'] ?? null,
            'prioritas' => $v['prioritas'] ?? null,
            'nomor' => $teks('nomor'),
            'milikSaya' => (bool) ($v['milikSaya'] ?? false),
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
