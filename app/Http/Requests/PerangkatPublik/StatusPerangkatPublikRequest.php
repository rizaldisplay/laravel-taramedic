<?php

namespace App\Http\Requests\PerangkatPublik;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /perangkat-publik/{id}/status { aktif } */
class StatusPerangkatPublikRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('public-devices.manage') ?? false;
    }

    public function rules(): array
    {
        return ['aktif' => ['required', 'boolean']];
    }

    public function aktif(): bool
    {
        return $this->boolean('aktif');
    }
}
