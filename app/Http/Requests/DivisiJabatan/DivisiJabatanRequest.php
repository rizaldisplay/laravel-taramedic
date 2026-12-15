<?php

namespace App\Http\Requests\DivisiJabatan;

use App\Models\SdmkReference;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /divisi-jabatan/{jenis} (kode dibuat otomatis bila kosong) dan PUT /divisi-jabatan/{jenis}/{id}.
 * Keunikan kode/nama dan aturan divisi aktif diperiksa di DivisiJabatanService (dipakai juga oleh impor).
 */
class DivisiJabatanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', SdmkReference::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(array_filter([
            'kode' => is_string($this->input('kode')) && trim($this->input('kode')) !== '' ? strtoupper(trim($this->input('kode'))) : null,
            'nama' => is_string($this->input('nama')) ? trim($this->input('nama')) : null,
            'keterangan' => is_string($this->input('keterangan')) ? trim($this->input('keterangan')) : null,
        ], fn ($v) => $v !== null));
    }

    public function rules(): array
    {
        $ubah = $this->isMethod('put');

        return [
            'kode' => [$ubah ? 'required' : 'nullable', 'regex:/^[A-Z0-9][A-Z0-9-]{1,29}$/'],
            'nama' => ['required', 'string', 'min:2', 'max:100'],
            'keterangan' => ['nullable', 'string', 'max:255'],
            'divisiId' => [$this->route('jenis') === 'jabatan' ? 'required' : 'prohibited', 'integer'],
        ];
    }

    public function attributes(): array
    {
        return ['kode' => 'Kode', 'nama' => 'Nama', 'keterangan' => 'Keterangan', 'divisiId' => 'Divisi'];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'regex' => ':attribute hanya boleh huruf besar, angka, dan tanda hubung (2-30 karakter).',
            'min' => ':attribute minimal :min karakter.',
            'max' => ':attribute maksimal :max karakter.',
            'prohibited' => ':attribute tidak berlaku untuk divisi.',
        ];
    }

    /** @return array{kode: ?string, nama: string, keterangan: ?string, divisiId: ?int} */
    public function isian(): array
    {
        $v = $this->validated();

        return [
            'kode' => $v['kode'] ?? null,
            'nama' => $v['nama'],
            'keterangan' => ($v['keterangan'] ?? '') !== '' ? $v['keterangan'] : null,
            'divisiId' => isset($v['divisiId']) ? (int) $v['divisiId'] : null,
        ];
    }
}
