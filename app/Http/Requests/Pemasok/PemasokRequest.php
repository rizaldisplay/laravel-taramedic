<?php

namespace App\Http\Requests\Pemasok;

use App\Enums\Pengadaan\JenisPemasok;
use App\Models\Supplier;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /pemasok (kode otomatis bila kosong) dan PUT /pemasok/{pemasok}. */
class PemasokRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Supplier::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $teks = fn (string $k) => is_string($this->input($k)) ? trim($this->input($k)) : $this->input($k);
        $this->merge([
            'kode' => is_string($this->input('kode')) && trim($this->input('kode')) !== '' ? strtoupper(trim($this->input('kode'))) : null,
            'nama' => $teks('nama'),
            'telepon' => $teks('telepon') === '' ? null : $teks('telepon'),
            'email' => $teks('email') === '' ? null : (is_string($teks('email')) ? strtolower($teks('email')) : $teks('email')),
            'alamat' => $teks('alamat') === '' ? null : $teks('alamat'),
        ]);
    }

    public function rules(): array
    {
        $pemasok = $this->route('pemasok');

        return [
            'kode' => [$pemasok ? 'required' : 'nullable', 'regex:/^[A-Z0-9][A-Z0-9-]{1,19}$/', Rule::unique('suppliers', 'kode')->ignore($pemasok?->id)],
            'nama' => ['required', 'string', 'min:2', 'max:150'],
            'jenis' => ['required', Rule::enum(JenisPemasok::class)],
            'telepon' => ['nullable', 'regex:/^[0-9+()\-\s]{6,20}$/'],
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'alamat' => ['nullable', 'string', 'max:255'],
            'tempoHari' => ['required', 'integer', 'min:0', 'max:365'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
        ];
    }

    public function attributes(): array
    {
        return ['kode' => 'Kode pemasok', 'nama' => 'Nama pemasok', 'jenis' => 'Jenis', 'telepon' => 'No. telepon', 'email' => 'Email',
            'alamat' => 'Alamat', 'tempoHari' => 'Tempo', 'status' => 'Status'];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'kode.regex' => 'Kode pemasok hanya huruf besar, angka, dan tanda hubung (2-20 karakter).',
            'telepon.regex' => 'No. telepon hanya angka, spasi, +, -, dan tanda kurung (6-20 karakter).',
            'unique' => ':attribute sudah digunakan.',
            'email' => 'Format email tidak valid.',
            'min' => ':attribute minimal :min.',
            'max' => ':attribute maksimal :max.',
            'integer' => ':attribute harus berupa angka bulat.',
            'enum' => ':attribute tidak valid.',
            'in' => ':attribute tidak valid.',
        ];
    }

    /** @return array<string, mixed> kolom tabel suppliers */
    public function kolom(): array
    {
        $v = $this->validated();
        $data = [
            'nama' => $v['nama'], 'jenis' => $v['jenis'], 'telepon' => $v['telepon'] ?? null, 'email' => $v['email'] ?? null,
            'alamat' => $v['alamat'] ?? null, 'tempo_hari' => (int) $v['tempoHari'],
        ];
        if ($v['kode'] ?? null) {
            $data['kode'] = $v['kode'];
        }
        if (isset($v['status'])) {
            $data['is_active'] = $v['status'] === 'aktif';
        }

        return $data;
    }
}
