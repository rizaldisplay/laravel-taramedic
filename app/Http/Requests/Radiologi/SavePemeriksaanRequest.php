<?php

namespace App\Http\Requests\Radiologi;

use App\Enums\Radiologi\JenisReferensi;
use App\Enums\Radiologi\KebutuhanKontras;
use App\Models\RadiologyExam;
use App\Support\Terminology\Loinc;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/** Tambah/ubah item katalog pemeriksaan radiologi. */
class SavePemeriksaanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', RadiologyExam::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'kode' => is_string($this->input('kode')) ? strtoupper(trim($this->input('kode'))) : $this->input('kode'),
            'loincCode' => is_string($this->input('loincCode')) ? (trim($this->input('loincCode')) ?: null) : $this->input('loincCode'),
            'icd9cmCode' => is_string($this->input('icd9cmCode')) ? (trim($this->input('icd9cmCode')) ?: null) : $this->input('icd9cmCode'),
        ]);
    }

    public function rules(): array
    {
        $ref = fn (JenisReferensi $j): Exists => Rule::exists('radiology_references', 'id')
            ->where('jenis', $j->value)->where('is_active', true);

        return [
            'kode' => ['required', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/',
                Rule::unique('radiology_exams', 'kode')->ignore($this->route('pemeriksaan')?->id)],
            'nama' => ['required', 'string', 'max:150'],
            'deskripsi' => ['nullable', 'string', 'max:2000'],
            'aktif' => ['sometimes', 'boolean'],
            'kategoriId' => ['required', 'integer', $ref(JenisReferensi::Kategori)],
            'modalitasId' => ['required', 'integer', $ref(JenisReferensi::Modalitas)],
            'lokasiAnatomiId' => ['nullable', 'integer', $ref(JenisReferensi::LokasiAnatomi)],
            'proyeksiIds' => ['nullable', 'array', 'max:10'],
            'proyeksiIds.*' => ['integer', 'distinct', $ref(JenisReferensi::Proyeksi)],
            'kontras' => ['required', Rule::enum(KebutuhanKontras::class)],
            'bahanKontrasId' => ['nullable', 'required_if:kontras,dengan', 'prohibited_if:kontras,tanpa', 'integer', $ref(JenisReferensi::BahanKontras)],
            'butuhLateralitas' => ['boolean'],
            'loincCode' => ['nullable', 'string', function (string $a, mixed $v, Closure $fail) {
                if (! Loinc::isValid((string) $v)) {
                    $fail('Kode LOINC tidak valid. Format: angka-checkdigit, mis. 24648-8.');
                }
            }],
            'loincDisplay' => ['nullable', 'required_with:loincCode', 'string', 'max:255'],
            'icd9cmCode' => ['nullable', 'regex:/^\d{2}(\.\d{1,2})?$/'],
            'persiapan' => ['nullable', 'string', 'max:1000'],
            'durasiMenit' => ['nullable', 'integer', 'between:1,480'],
            'urutan' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }

    public function attributes(): array
    {
        return [
            'kategoriId' => 'kategori', 'modalitasId' => 'modalitas', 'lokasiAnatomiId' => 'lokasi anatomi',
            'proyeksiIds' => 'proyeksi', 'proyeksiIds.*' => 'proyeksi', 'bahanKontrasId' => 'bahan kontras',
            'loincCode' => 'kode LOINC', 'loincDisplay' => 'nama LOINC', 'icd9cmCode' => 'kode ICD-9-CM',
            'durasiMenit' => 'durasi',
        ];
    }

    public function messages(): array
    {
        return [
            'kode.regex' => 'Kode hanya boleh huruf besar, angka, titik, minus, atau garis bawah.',
            'icd9cmCode.regex' => 'Format ICD-9-CM: 2 digit dengan desimal opsional, mis. 87.44.',
            'bahanKontrasId.required_if' => 'Bahan kontras wajib dipilih untuk pemeriksaan dengan kontras.',
            'bahanKontrasId.prohibited_if' => 'Pemeriksaan tanpa kontras tidak boleh memiliki bahan kontras.',
        ];
    }

    /** Status aktif dari form (null = tidak diubah). */
    public function aktif(): ?bool
    {
        return $this->has('aktif') ? $this->boolean('aktif') : null;
    }

    /** @return array<string, mixed> */
    public function toAttributes(): array
    {
        $v = $this->validated();

        return [
            'kode' => $v['kode'],
            'nama' => trim($v['nama']),
            'deskripsi' => isset($v['deskripsi']) ? (trim($v['deskripsi']) ?: null) : null,
            'kategori_id' => (int) $v['kategoriId'],
            'modalitas_id' => (int) $v['modalitasId'],
            'lokasi_anatomi_id' => isset($v['lokasiAnatomiId']) ? (int) $v['lokasiAnatomiId'] : null,
            'proyeksi_ids' => array_values(array_map('intval', $v['proyeksiIds'] ?? [])) ?: null,
            'kontras' => $v['kontras'],
            'bahan_kontras_id' => isset($v['bahanKontrasId']) ? (int) $v['bahanKontrasId'] : null,
            'butuh_lateralitas' => (bool) ($v['butuhLateralitas'] ?? false),
            'loinc_code' => $v['loincCode'] ?? null,
            'loinc_display' => isset($v['loincCode']) ? ($v['loincDisplay'] ?? null) : null,
            'icd9cm_code' => $v['icd9cmCode'] ?? null,
            'persiapan' => isset($v['persiapan']) ? (trim($v['persiapan']) ?: null) : null,
            'durasi_menit' => $v['durasiMenit'] ?? null,
            'urutan' => (int) ($v['urutan'] ?? 0),
        ];
    }
}
