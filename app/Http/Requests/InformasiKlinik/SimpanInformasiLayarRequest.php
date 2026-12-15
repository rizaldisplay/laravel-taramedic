<?php

namespace App\Http\Requests\InformasiKlinik;

use App\Enums\InformasiKlinik\KategoriInformasi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /informasi-klinik/informasi, PUT /informasi-klinik/informasi/{id}. Kategori hanya saat dibuat. */
class SimpanInformasiLayarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('clinic-info.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $rapi = [];
        foreach (['judul', 'deskripsi', 'kontakAtauJam', 'tautanReservasi'] as $k) {
            $v = $this->input($k);
            $rapi[$k] = is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
        }
        // Form menampilkan urutan sebagai "01".
        $urutan = $this->input('urutan');
        if (is_string($urutan) && preg_match('/^\s*\d+\s*$/', $urutan)) {
            $rapi['urutan'] = (int) $urutan;
        }
        $this->merge($rapi);
    }

    public function rules(): array
    {
        $baru = $this->isMethod('post');

        return [
            'kategori' => [$baru ? 'required' : 'prohibited', Rule::enum(KategoriInformasi::class)],
            'judul' => ['required', 'string', 'max:120'],
            'deskripsi' => ['required', 'string', 'max:300'],
            'kontakAtauJam' => ['nullable', 'string', 'max:60'],
            'tautanReservasi' => ['nullable', 'url:http,https', 'max:255'],
            'urutan' => ['required', 'integer', 'min:1', 'max:999'],
            'status' => ['required', Rule::in(['aktif', 'nonaktif'])],
        ];
    }

    public function messages(): array
    {
        return ['urutan.integer' => 'Urutan tampil harus berupa angka, contoh 01.'];
    }

    public function attributes(): array
    {
        return [
            'judul' => 'judul informasi',
            'deskripsi' => 'isi informasi',
            'kontakAtauJam' => 'jam layanan / kontak',
            'tautanReservasi' => 'tautan reservasi',
            'urutan' => 'urutan tampil',
        ];
    }

    /** @return array{kategori?: string, judul: string, deskripsi: string, kontak_atau_jam: ?string, tautan_reservasi: ?string, urutan: int, is_active: bool} */
    public function toData(): array
    {
        $v = $this->validated();
        $data = [
            'judul' => $v['judul'],
            'deskripsi' => $v['deskripsi'],
            'kontak_atau_jam' => $v['kontakAtauJam'] ?? null,
            'tautan_reservasi' => $v['tautanReservasi'] ?? null,
            'urutan' => (int) $v['urutan'],
            'is_active' => $v['status'] === 'aktif',
        ];
        if (isset($v['kategori'])) {
            $data['kategori'] = $v['kategori'];
        }

        return $data;
    }
}
