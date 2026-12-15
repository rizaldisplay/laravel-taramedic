<?php

namespace App\Http\Requests\UnitPoli;

use App\Models\Poli;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /unit-poli/{poli}/petugas { userId } */
class TugaskanPetugasRequest extends FormRequest
{
    public function authorize(): bool
    {
        $poli = $this->route('poli');

        return $poli instanceof Poli && ($this->user()?->can('update', $poli) ?? false);
    }

    public function rules(): array
    {
        return ['userId' => ['required', 'integer', Rule::exists('users', 'id')]];
    }

    public function attributes(): array
    {
        return ['userId' => 'akun staf'];
    }
}
