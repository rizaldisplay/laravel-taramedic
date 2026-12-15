<?php

namespace App\Http\Requests\Sdmk;

use App\Models\HealthWorker;

/** Aksi massal roster SDMK: { ids: int[] (maks 100), tandai?: bool }. Hak akses dicek per aksi di controller. */
class IdsSdmkRequest extends SdmkRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage', HealthWorker::class);
    }

    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'min:1', 'distinct'],
            'tandai' => ['sometimes', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['ids' => 'Pilihan SDMK', 'ids.*' => 'Pilihan SDMK', 'tandai' => 'Tandai'];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_values(array_map('intval', $this->validated('ids')));
    }
}
