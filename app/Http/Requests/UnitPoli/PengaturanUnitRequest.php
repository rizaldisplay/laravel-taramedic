<?php

namespace App\Http\Requests\UnitPoli;

use App\Enums\Masterdata\UnitPoli\ModeLayanan;
use App\Models\Poli;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /unit-poli/{poli}/pengaturan { modeLayanan, kuotaHarian|null } */
class PengaturanUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        $poli = $this->route('poli');

        return $poli instanceof Poli && ($this->user()?->can('update', $poli) ?? false);
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('kuotaHarian') === '') {
            $this->merge(['kuotaHarian' => null]);
        }
    }

    public function rules(): array
    {
        return [
            'modeLayanan' => ['required', Rule::enum(ModeLayanan::class)],
            'kuotaHarian' => ['nullable', 'integer', 'min:1', 'max:9999'],
        ];
    }

    public function attributes(): array
    {
        return ['modeLayanan' => 'mode layanan', 'kuotaHarian' => 'kuota harian'];
    }

    /** @return array{mode_layanan: string, kuota_harian: ?int} */
    public function toData(): array
    {
        $k = $this->validated('kuotaHarian');

        return ['mode_layanan' => $this->validated('modeLayanan'), 'kuota_harian' => $k === null ? null : (int) $k];
    }
}
