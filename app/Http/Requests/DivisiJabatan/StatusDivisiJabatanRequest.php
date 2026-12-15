<?php

namespace App\Http\Requests\DivisiJabatan;

use App\Models\SdmkReference;
use Illuminate\Foundation\Http\FormRequest;

/** PUT /divisi-jabatan/{jenis}/{id}/status { status: aktif|nonaktif } */
class StatusDivisiJabatanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SdmkReference::class) ?? false;
    }

    public function rules(): array
    {
        return ['status' => ['required', 'in:aktif,nonaktif']];
    }

    public function messages(): array
    {
        return ['status.required' => 'Status wajib diisi.', 'status.in' => 'Status harus aktif atau nonaktif.'];
    }

    public function aktif(): bool
    {
        return $this->validated('status') === 'aktif';
    }
}
