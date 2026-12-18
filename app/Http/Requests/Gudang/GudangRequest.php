<?php

namespace App\Http\Requests\Gudang;

use App\Enums\Persediaan\TipeGudang;
use App\Models\Warehouse;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /gudang dan PUT /gudang/{gudang}. Body: kode, nama, tipe, lokasi, catatan? */
class GudangRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Warehouse::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $teks = fn (string $k) => is_string($this->input($k)) ? trim($this->input($k)) : $this->input($k);
        $this->merge([
            'kode' => is_string($this->input('kode')) ? strtoupper(trim($this->input('kode'))) : $this->input('kode'),
            'nama' => is_string($this->input('nama')) ? preg_replace('/\s+/', ' ', trim($this->input('nama'))) : $this->input('nama'),
            'lokasi' => $teks('lokasi'),
            'catatan' => $teks('catatan') === '' ? null : $teks('catatan'),
        ]);
    }

    public function rules(): array
    {
        return [
            'kode' => ['required', 'regex:/^[A-Z0-9][A-Z0-9-]{1,19}$/'],
            'nama' => ['required', 'string', 'min:2', 'max:100'],
            'tipe' => ['required', Rule::enum(TipeGudang::class)],
            'lokasi' => ['required', 'string', 'min:2', 'max:150'],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return ['kode' => 'Kode gudang', 'nama' => 'Nama gudang', 'tipe' => 'Tipe gudang', 'lokasi' => 'Lokasi', 'catatan' => 'Catatan'];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'kode.regex' => 'Kode gudang hanya huruf besar, angka, dan tanda hubung (2-20 karakter).',
            'min' => ':attribute minimal :min karakter.',
            'max' => ':attribute maksimal :max karakter.',
            'enum' => ':attribute tidak valid.',
        ];
    }

    /** @return array{kode: string, nama: string, tipe: string, lokasi: string, catatan: ?string} */
    public function kolom(): array
    {
        $v = $this->validated();

        return ['kode' => $v['kode'], 'nama' => $v['nama'], 'tipe' => $v['tipe'], 'lokasi' => $v['lokasi'], 'catatan' => $v['catatan'] ?? null];
    }
}
