<?php

namespace App\Http\Requests\AlatReusable;

use App\Enums\Persediaan\StatusAlat;
use App\Models\MedicalAsset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /alat-reusable { kodeAset?, namaAlat, nomorSerial?, merkModel?, lokasi, kalibrasiBerikutnya?, status, catatan? }
 * PUT /alat-reusable/{alat} { kodeAset, namaAlat, nomorSerial?, merkModel?, kalibrasiBerikutnya?, catatan? }
 * (lokasi & status hanya lewat event lifecycle).
 */
class AlatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', MedicalAsset::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['kodeAset', 'namaAlat', 'nomorSerial', 'merkModel', 'lokasi', 'catatan'] as $k) {
            if (is_string($this->input($k))) {
                $this->merge([$k => trim($this->input($k)) === '' ? null : trim($this->input($k))]);
            }
        }
        if (is_string($this->input('kodeAset'))) {
            $this->merge(['kodeAset' => mb_strtoupper($this->input('kodeAset'))]);
        }
    }

    public function rules(): array
    {
        $buat = $this->route('alat') === null;

        return [
            'kodeAset' => [$buat ? 'nullable' : 'required', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9.\/_-]*$/'],
            'namaAlat' => ['required', 'string', 'max:150'],
            'nomorSerial' => ['nullable', 'string', 'max:100'],
            'merkModel' => ['nullable', 'string', 'max:150'],
            'lokasi' => [$buat ? 'required' : 'prohibited', 'string', 'max:120'],
            'kalibrasiBerikutnya' => ['nullable', 'date_format:Y-m-d'],
            'status' => [$buat ? 'required' : 'prohibited', Rule::enum(StatusAlat::class)],
            'catatan' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'kodeAset' => 'Kode aset', 'namaAlat' => 'Nama alat', 'nomorSerial' => 'Nomor serial', 'merkModel' => 'Merk / model',
            'lokasi' => 'Lokasi', 'kalibrasiBerikutnya' => 'Kalibrasi berikutnya', 'status' => 'Status', 'catatan' => 'Catatan',
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'max' => ':attribute maksimal :max karakter.',
            'kodeAset.regex' => 'Kode aset hanya huruf, angka, titik, garis miring, garis bawah, atau tanda hubung.',
            'date_format' => ':attribute tidak valid.',
            'prohibited' => ':attribute diubah lewat event lifecycle.',
            'enum' => ':attribute tidak valid.',
        ];
    }

    /** @return array<string, mixed> */
    public function kolom(): array
    {
        $v = $this->validated();

        return [
            'kode' => $v['kodeAset'] ?? null,
            'nama' => $v['namaAlat'],
            'nomor_seri' => $v['nomorSerial'] ?? null,
            'merk_model' => $v['merkModel'] ?? null,
            'lokasi' => $v['lokasi'] ?? null,
            'kalibrasi_berikutnya' => $v['kalibrasiBerikutnya'] ?? null,
            'status' => $v['status'] ?? null,
            'catatan' => $v['catatan'] ?? null,
        ];
    }
}
