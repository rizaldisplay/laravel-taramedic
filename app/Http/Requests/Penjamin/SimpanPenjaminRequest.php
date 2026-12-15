<?php

namespace App\Http\Requests\Penjamin;

use App\Enums\Tarif\Penjamin as JenisTarif;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /master-penjamin, PUT /master-penjamin/{payer}. Kode hanya saat dibuat. */
class SimpanPenjaminRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('payers.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $kode = $this->input('kode');
        $this->merge([
            'kode' => is_string($kode) ? preg_replace('/[\s\-]+/', '_', strtoupper(trim($kode))) : $kode,
            'nama' => is_string($this->input('nama')) ? trim($this->input('nama')) : $this->input('nama'),
            'deskripsi' => is_string($this->input('deskripsi')) && trim($this->input('deskripsi')) !== '' ? trim($this->input('deskripsi')) : null,
        ]);
    }

    public function rules(): array
    {
        $payer = $this->route('payer');

        return [
            'kode' => $payer
                ? ['nullable']
                : ['required', 'regex:/^[A-Z0-9][A-Z0-9_]{1,29}$/', Rule::unique('payers', 'kode')],
            'nama' => ['required', 'string', 'min:2', 'max:100', Rule::unique('payers', 'nama')->ignore($payer?->id)],
            'deskripsi' => ['nullable', 'string', 'max:255'],
            'jenisTarif' => ['required', Rule::enum(JenisTarif::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'kode.regex' => 'Kode 2–30 karakter: huruf besar, angka, atau garis bawah.',
            'kode.unique' => 'Kode sudah dipakai penjamin lain.',
            'nama.unique' => 'Nama sudah dipakai penjamin lain.',
        ];
    }

    public function attributes(): array
    {
        return ['kode' => 'kode', 'nama' => 'nama penjamin', 'deskripsi' => 'deskripsi', 'jenisTarif' => 'jenis tarif'];
    }

    /** @return array{kode?: string, nama: string, deskripsi: ?string, jenis_tarif: string} */
    public function toData(): array
    {
        $v = $this->validated();
        $data = ['nama' => $v['nama'], 'deskripsi' => $v['deskripsi'] ?? null, 'jenis_tarif' => $v['jenisTarif']];
        if (! $this->route('payer')) {
            $data['kode'] = $v['kode'];
        }

        return $data;
    }
}
