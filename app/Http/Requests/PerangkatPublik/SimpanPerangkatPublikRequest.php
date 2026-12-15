<?php

namespace App\Http\Requests\PerangkatPublik;

use App\Enums\PerangkatPublik\JenisPerangkatPublik;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /perangkat-publik, PUT /perangkat-publik/{id} { nama, jenis, unit } */
class SimpanPerangkatPublikRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('public-devices.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['nama' => preg_replace('/\s+/', ' ', trim((string) $this->input('nama')))]);
    }

    public function rules(): array
    {
        $id = $this->route('perangkat')?->id;

        return [
            'nama' => [
                'required', 'string', 'min:3', 'max:100',
                Rule::unique('public_devices', 'nama')->where(fn ($q) => $q->where('status', '!=', 'dicabut'))->ignore($id),
            ],
            'jenis' => ['required', Rule::enum(JenisPerangkatPublik::class)],
            'unit' => ['required', 'string', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return ['nama.unique' => 'Nama perangkat sudah dipakai perangkat lain.'];
    }

    public function attributes(): array
    {
        return ['nama' => 'nama perangkat', 'jenis' => 'jenis perangkat', 'unit' => 'unit layanan'];
    }

    /** @return array{nama: string, jenis: string, unit: string} */
    public function atribut(): array
    {
        return $this->only(['nama', 'jenis', 'unit']);
    }
}
