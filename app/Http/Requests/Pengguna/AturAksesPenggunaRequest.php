<?php

namespace App\Http\Requests\Pengguna;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /pengguna/{pengguna}/akses { profesi, jabatan, unitKerjaId, role } */
class AturAksesPenggunaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('pengguna')) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'profesi' => is_string($this->profesi) ? trim($this->profesi) : $this->profesi,
            'jabatan' => is_string($this->jabatan) && trim($this->jabatan) !== '' ? trim($this->jabatan) : null,
        ]);
    }

    public function rules(): array
    {
        return [
            'profesi' => ['required', 'string', 'max:80'],
            'jabatan' => ['nullable', 'string', 'max:80'],
            'unitKerjaId' => ['nullable', 'integer', Rule::exists('polis', 'id')],
            'role' => ['required', Rule::enum(UserRole::class)],
        ];
    }

    public function attributes(): array
    {
        return ['profesi' => 'profesi', 'jabatan' => 'jabatan', 'unitKerjaId' => 'unit kerja', 'role' => 'role sistem'];
    }

    /** @return array{profesi: string, jabatan: ?string, unit_kerja_id: ?int, role: UserRole} */
    public function toAttributes(): array
    {
        $unit = $this->validated('unitKerjaId');

        return [
            'profesi' => $this->validated('profesi'),
            'jabatan' => $this->validated('jabatan'),
            'unit_kerja_id' => $unit === null ? null : (int) $unit,
            'role' => UserRole::from($this->validated('role')),
        ];
    }
}
