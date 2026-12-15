<?php

namespace App\Http\Requests\InformasiKlinik;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/** POST /informasi-klinik/profil (multipart: field profil + logo opsional). */
class SimpanProfilKlinikRequest extends FormRequest
{
    public const MAKS_LOGO_KB = 2048;

    public function authorize(): bool
    {
        return $this->user()?->can('clinic-info.manage') ?? false;
    }

    protected function prepareForValidation(): void
    {
        $rapi = [];
        foreach (['namaKlinik', 'slogan', 'alamatKlinik', 'nomorTelepon', 'email', 'situsWeb', 'catatanTiketAntrean'] as $k) {
            $v = $this->input($k);
            $rapi[$k] = is_string($v) ? trim($v) : $v;
        }
        // "www.klinik.id" diterima: lengkapi skema agar tautan bisa dibuka.
        if (is_string($rapi['situsWeb']) && $rapi['situsWeb'] !== '' && ! preg_match('#^https?://#i', $rapi['situsWeb'])) {
            $rapi['situsWeb'] = 'https://'.$rapi['situsWeb'];
        }
        $this->merge($rapi);
    }

    public function rules(): array
    {
        return [
            'namaKlinik' => ['required', 'string', 'max:150'],
            'slogan' => ['nullable', 'string', 'max:150'],
            'alamatKlinik' => ['nullable', 'string', 'max:500'],
            'nomorTelepon' => ['nullable', 'string', 'regex:/^[0-9+()\-.\s]{5,30}$/'],
            'email' => ['nullable', 'email:rfc', 'max:150'],
            'situsWeb' => ['nullable', 'url:http,https', 'max:255'],
            'catatanTiketAntrean' => ['nullable', 'string', 'max:200'],
            // SVG sengaja tidak diterima (bisa berisi skrip).
            'logo' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:'.self::MAKS_LOGO_KB],
            'hapusLogo' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'nomorTelepon.regex' => 'Nomor telepon hanya angka, spasi, +, (, ), titik, atau tanda hubung (5–30 karakter).',
            'logo.mimes' => 'Format logo harus PNG, JPEG, atau WebP.',
            'logo.mimetypes' => 'Format logo harus PNG, JPEG, atau WebP.',
            'logo.max' => 'Ukuran berkas melebihi batas maksimal 2 MiB.',
        ];
    }

    public function attributes(): array
    {
        return [
            'namaKlinik' => 'nama klinik',
            'alamatKlinik' => 'alamat klinik',
            'nomorTelepon' => 'nomor telepon',
            'situsWeb' => 'situs web',
            'catatanTiketAntrean' => 'catatan tiket antrean',
        ];
    }

    /** @return array<string, string> */
    public function toData(): array
    {
        $v = $this->validated();

        return [
            'nama_klinik' => $v['namaKlinik'],
            'slogan' => $v['slogan'] ?? '',
            'alamat' => $v['alamatKlinik'] ?? '',
            'telepon' => $v['nomorTelepon'] ?? '',
            'email' => $v['email'] ?? '',
            'situs_web' => $v['situsWeb'] ?? '',
            'catatan_tiket' => $v['catatanTiketAntrean'] ?? '',
        ];
    }

    public function logo(): ?UploadedFile
    {
        $f = $this->file('logo');

        return $f instanceof UploadedFile ? $f : null;
    }

    public function hapusLogo(): bool
    {
        return (bool) ($this->validated('hapusLogo') ?? false);
    }
}
