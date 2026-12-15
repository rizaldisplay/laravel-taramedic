<?php

namespace App\Http\Requests\PermintaanPengadaan;

use Illuminate\Foundation\Http\FormRequest;

/** POST /permintaan-pengadaan/{id}/ajukan|tarik {catatan?}. Hak per objek dicek di controller (policy manage). */
class CatatanPermintaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return ['catatan' => ['nullable', 'string', 'max:500']];
    }

    public function catatan(): ?string
    {
        $c = trim((string) $this->validated('catatan', ''));

        return $c !== '' ? $c : null;
    }
}
