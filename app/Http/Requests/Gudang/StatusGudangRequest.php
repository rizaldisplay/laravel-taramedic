<?php

namespace App\Http\Requests\Gudang;

use App\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;

/** PATCH /gudang/{gudang}/status { status: aktif|nonaktif } (Arsipkan = nonaktif). */
class StatusGudangRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Warehouse::class) ?? false;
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
