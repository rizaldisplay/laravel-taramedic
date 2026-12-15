<?php

namespace App\Http\Requests\PerangkatPublik;

use Illuminate\Foundation\Http\FormRequest;

/**
 * { kode } — dipakai halaman pairing perangkat (publik) dan admin (periksa/hubungkan).
 * Otorisasi admin diperiksa di controller; endpoint publik dilindungi throttle.
 */
class KodePairingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['kode' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9\- ]+$/']];
    }

    public function attributes(): array
    {
        return ['kode' => 'kode pairing'];
    }

    public function kode(): string
    {
        return (string) $this->validated('kode');
    }
}
