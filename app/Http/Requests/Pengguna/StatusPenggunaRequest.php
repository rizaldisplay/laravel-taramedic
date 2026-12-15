<?php

namespace App\Http\Requests\Pengguna;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /pengguna/{pengguna}/status { aktif } */
class StatusPenggunaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('pengguna')) ?? false;
    }

    public function rules(): array
    {
        return ['aktif' => ['required', 'boolean']];
    }

    public function aktif(): bool
    {
        return (bool) $this->validated('aktif');
    }
}
