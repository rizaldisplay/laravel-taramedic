<?php

namespace App\Http\Requests\Sdmk;

use App\Enums\StatusSdmk;
use App\Models\HealthWorker;
use App\Services\Sdmk\SdmkRosterService;
use Illuminate\Validation\Rule;

class ListSdmkRequest extends SdmkRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('viewAny', HealthWorker::class);
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(StatusSdmk::class)],
            'profesi' => ['nullable', 'string', 'max:80'],
            'kompetensi' => ['nullable', 'string', 'max:80'],
            'poliId' => ['nullable', 'integer', 'min:1'],
            'statusSip' => ['nullable', Rule::in(SdmkRosterService::STATUS_SIP)],
            'kelengkapan' => ['nullable', Rule::in(['draf', 'lengkap'])],
            'dataUji' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    /** @return array<string, mixed> */
    public function filters(): array
    {
        $v = $this->validated();

        return [
            'search' => $v['search'] ?? null,
            'status' => $v['status'] ?? null,
            'profesi' => $v['profesi'] ?? null,
            'kompetensi' => $v['kompetensi'] ?? null,
            'poliId' => $v['poliId'] ?? null,
            'statusSip' => $v['statusSip'] ?? null,
            'kelengkapan' => $v['kelengkapan'] ?? null,
            'dataUji' => array_key_exists('dataUji', $v) && $v['dataUji'] !== null ? (bool) $v['dataUji'] : null,
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('perPage') ?? 10);
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }
}
