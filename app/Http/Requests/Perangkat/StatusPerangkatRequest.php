<?php

namespace App\Http\Requests\Perangkat;

use Illuminate\Foundation\Http\FormRequest;

/** PATCH /perangkat-pegawai/perangkat/{id}/status { diblokir } */
class StatusPerangkatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('devices.manage') ?? false;
    }

    public function rules(): array
    {
        return ['diblokir' => ['required', 'boolean']];
    }

    public function diblokir(): bool
    {
        return $this->boolean('diblokir');
    }
}
