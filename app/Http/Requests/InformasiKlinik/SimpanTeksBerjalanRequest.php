<?php

namespace App\Http\Requests\InformasiKlinik;

use App\Enums\InformasiKlinik\KecepatanTeksBerjalan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /informasi-klinik/teks-berjalan */
class SimpanTeksBerjalanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('clinic-info.manage') ?? false;
    }

    public function rules(): array
    {
        return [
            'aktif' => ['required', 'boolean'],
            'kecepatan' => ['required', Rule::enum(KecepatanTeksBerjalan::class)],
            'jedaMs' => ['required', 'integer', 'min:200', 'max:10000'],
        ];
    }

    public function attributes(): array
    {
        return ['jedaMs' => 'jeda antarpesan'];
    }

    /** @return array{aktif: bool, kecepatan: string, jeda_ms: int} */
    public function toData(): array
    {
        $v = $this->validated();

        return ['aktif' => (bool) $v['aktif'], 'kecepatan' => $v['kecepatan'], 'jeda_ms' => (int) $v['jedaMs']];
    }
}
