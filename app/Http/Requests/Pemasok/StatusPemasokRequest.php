<?php

namespace App\Http\Requests\Pemasok;

use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;

/** PATCH /pemasok/{pemasok}/status { status: aktif|nonaktif } (Arsip = nonaktif). */
class StatusPemasokRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Supplier::class) ?? false;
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
