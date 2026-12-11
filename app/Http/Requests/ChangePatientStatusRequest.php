<?php

namespace App\Http\Requests;

use App\Enums\Patient\AlasanNonaktif;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangePatientStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('patient')) ?? false;
    }

    public function rules(): array
    {
        return [
            'aktif' => ['required', 'boolean'],
            'alasan' => ['exclude_if:aktif,true', 'required', Rule::enum(AlasanNonaktif::class)],
            'catatan' => ['exclude_if:aktif,true', 'nullable', 'string', 'max:255', 'required_if:alasan,lainnya'],
        ];
    }

    public function attributes(): array
    {
        return ['alasan' => 'alasan nonaktif', 'catatan' => 'catatan'];
    }

    public function aktif(): bool
    {
        return $this->boolean('aktif');
    }

    public function alasan(): ?AlasanNonaktif
    {
        return AlasanNonaktif::tryFrom((string) $this->validated('alasan'));
    }

    public function catatan(): ?string
    {
        $c = trim((string) $this->validated('catatan'));

        return $c === '' ? null : $c;
    }
}
