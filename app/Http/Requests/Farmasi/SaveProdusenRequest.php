<?php

namespace App\Http\Requests\Farmasi;

use App\Models\PharmacyManufacturer;
use Illuminate\Foundation\Http\FormRequest;

/** POST/PUT /master-farmasi/produsen. Kode MFR-xxxxxx dibuat otomatis dan tidak bisa diubah. */
class SaveProdusenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', PharmacyManufacturer::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach (['nama', 'negaraAsal', 'telepon', 'email', 'alamat', 'pemasokKode', 'pemasokNama', 'keterangan'] as $k) {
            if (is_string($this->input($k))) {
                $merge[$k] = trim($this->input($k)) === '' ? null : trim($this->input($k));
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        return [
            'nama' => ['required', 'string', 'min:2', 'max:150'],
            'negaraAsal' => ['nullable', 'string', 'max:80'],
            'telepon' => ['nullable', 'string', 'regex:/^[0-9+()\-\s]{6,30}$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'alamat' => ['nullable', 'string', 'max:500'],
            'pemasokKode' => ['nullable', 'string', 'max:30'],
            'pemasokNama' => ['nullable', 'string', 'max:150'],
            'keterangan' => ['nullable', 'string', 'max:1000'],
            'aktif' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'telepon.regex' => 'Nomor telepon hanya boleh angka, spasi, +, (, ), dan - (6-30 karakter).',
            'email' => 'Format email tidak valid.',
            'max' => ':attribute maksimal :max karakter.',
            'min' => ':attribute minimal :min karakter.',
        ];
    }

    public function attributes(): array
    {
        return ['nama' => 'Nama produsen', 'negaraAsal' => 'Negara asal', 'alamat' => 'Alamat', 'keterangan' => 'Keterangan'];
    }

    /** @return array<string, mixed> */
    public function toAttributes(): array
    {
        $v = $this->validated();

        return [
            'nama' => $v['nama'],
            'negara_asal' => $v['negaraAsal'] ?? null,
            'telepon' => $v['telepon'] ?? null,
            'email' => $v['email'] ?? null,
            'alamat' => $v['alamat'] ?? null,
            'pemasok_kode' => $v['pemasokKode'] ?? null,
            'pemasok_nama' => isset($v['pemasokKode']) ? ($v['pemasokNama'] ?? null) : null,
            'keterangan' => $v['keterangan'] ?? null,
        ];
    }
}
