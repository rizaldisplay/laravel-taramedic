<?php

namespace App\Http\Requests\Layanan;

use App\Models\ClinicService;
use App\Services\Layanan\MasterLayananService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Tambah/ubah layanan. Kode tidak bisa diubah setelah dibuat (dirujuk pendaftaran & tagihan). */
class SaveLayananRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', ClinicService::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if ($this->has('kode') && is_string($this->input('kode'))) {
            $merge['kode'] = MasterLayananService::normalKode($this->input('kode')) ?: null;
        }
        foreach (['nama', 'deskripsi'] as $k) {
            if (is_string($this->input($k))) {
                $merge[$k] = trim($this->input($k)) ?: null;
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $baru = $this->route('layanan') === null;
        $tarif = ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'];

        return [
            'kode' => [$baru ? 'required' : 'prohibited', 'string', 'regex:'.MasterLayananService::POLA_KODE],
            'nama' => ['required', 'string', 'max:150'],
            'deskripsi' => ['nullable', 'string', 'max:2000'],
            'tarifUmum' => [$baru ? 'required' : 'sometimes', 'numeric', 'min:0', 'max:999999999'],
            'tarifBpjs' => $tarif,
            'tarifAsuransi' => $tarif,
            'status' => ['sometimes', Rule::in(['aktif', 'nonaktif'])],
        ];
    }

    public function attributes(): array
    {
        return [
            'kode' => 'kode layanan', 'nama' => 'nama layanan', 'tarifUmum' => 'tarif umum',
            'tarifBpjs' => 'tarif BPJS internal', 'tarifAsuransi' => 'tarif asuransi internal',
        ];
    }

    public function messages(): array
    {
        return ['kode.regex' => 'Kode hanya boleh huruf, angka, titik, strip, garis bawah (maks. 40).'];
    }

    /** @return array<string, mixed> kolom model + tarif_* + aktif (hanya field yang dikirim) */
    public function toAttributes(): array
    {
        $v = $this->validated();
        $map = ['kode' => 'kode', 'nama' => 'nama', 'deskripsi' => 'deskripsi', 'tarifUmum' => 'tarif_umum', 'tarifBpjs' => 'tarif_bpjs', 'tarifAsuransi' => 'tarif_asuransi'];
        $out = [];
        foreach ($map as $api => $kolom) {
            if (array_key_exists($api, $v)) {
                $out[$kolom] = $v[$api];
            }
        }
        if (isset($v['status'])) {
            $out['aktif'] = $v['status'] === 'aktif';
        }

        return $out;
    }
}
