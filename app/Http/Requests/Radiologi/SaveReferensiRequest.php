<?php

namespace App\Http\Requests\Radiologi;

use App\Enums\Radiologi\JenisReferensi;
use App\Enums\Radiologi\RuteKontras;
use App\Enums\Radiologi\TipeInputParameter;
use App\Models\RadiologyReference;
use App\Support\Radiologi\DicomModality;
use App\Support\Terminology\Snomed;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tambah/ubah referensi radiologi. Aturan kode standar mengikuti SATUSEHAT:
 * modalitas = kode DICOM, lokasi anatomi = SNOMED CT (check digit Verhoeff),
 * bahan kontras = KFA (opsional), alat = AE Title DICOM (opsional).
 */
class SaveReferensiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', RadiologyReference::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $up = fn ($v) => is_string($v) ? strtoupper(trim($v)) : $v;
        $this->merge([
            'kode' => $up($this->input('kode')),
            'kodeStandar' => is_string($this->input('kodeStandar')) ? trim($this->input('kodeStandar')) : $this->input('kodeStandar'),
        ]);
        if ($this->jenis() === JenisReferensi::Modalitas) {
            $this->merge(['kodeStandar' => $up($this->input('kodeStandar'))]);
        }
        if (is_string($this->input('aeTitle'))) {
            $this->merge(['aeTitle' => $up($this->input('aeTitle'))]);
        }
    }

    public function rules(): array
    {
        $existing = $this->route('referensi');
        $jenis = $this->jenis();

        $rules = [
            'jenis' => [$existing ? 'prohibited' : 'required', Rule::enum(JenisReferensi::class)],
            'kode' => [
                'required', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/',
                Rule::unique('radiology_references', 'kode')
                    ->where('jenis', $jenis?->value)
                    ->ignore($existing?->id),
            ],
            'nama' => ['required', 'string', 'max:150'],
            'keterangan' => ['nullable', 'string', 'max:255'],
            'urutan' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'kodeStandar' => ['nullable', 'string', 'max:30'],
            'displayStandar' => ['nullable', 'string', 'max:150'],
        ];

        return match ($jenis) {
            JenisReferensi::Modalitas => [...$rules,
                'kodeStandar' => ['required', Rule::in(array_keys(DicomModality::CODES))],
            ],
            JenisReferensi::LokasiAnatomi => [...$rules,
                'kodeStandar' => ['required', 'string', function (string $attr, mixed $v, Closure $fail) {
                    if (! Snomed::isConceptId((string) $v)) {
                        $fail('Kode SNOMED CT tidak valid (periksa kembali digitnya).');
                    }
                }],
                'displayStandar' => ['required', 'string', 'max:150'],
            ],
            JenisReferensi::BahanKontras => [...$rules,
                'kodeStandar' => ['nullable', 'regex:/^\d{8,12}$/'],
                'displayStandar' => ['nullable', 'required_with:kodeStandar', 'string', 'max:150'],
                'rute' => ['required', Rule::enum(RuteKontras::class)],
            ],
            JenisReferensi::Alat => [...$rules,
                'modalitasId' => ['required', 'integer', Rule::exists('radiology_references', 'id')
                    ->where('jenis', JenisReferensi::Modalitas->value)->where('is_active', true)],
                'merkTipe' => ['nullable', 'string', 'max:100'],
                'nomorSeri' => ['nullable', 'string', 'max:60'],
                // DICOM AE Title: maks 16 karakter, tanpa backslash/kontrol.
                'aeTitle' => ['nullable', 'string', 'max:16', 'regex:/^[A-Z0-9_ -]+$/'],
            ],
            JenisReferensi::Parameter => [...$rules,
                'satuan' => ['required', 'string', 'max:20'],
                'tipeInput' => ['required', Rule::enum(TipeInputParameter::class)],
            ],
            default => $rules,
        };
    }

    public function attributes(): array
    {
        return [
            'kodeStandar' => match ($this->jenis()) {
                JenisReferensi::Modalitas => 'kode DICOM',
                JenisReferensi::LokasiAnatomi => 'kode SNOMED CT',
                JenisReferensi::BahanKontras => 'kode KFA',
                default => 'kode standar',
            },
            'displayStandar' => 'nama standar',
            'modalitasId' => 'modalitas',
            'aeTitle' => 'AE Title',
            'tipeInput' => 'tipe input',
        ];
    }

    public function messages(): array
    {
        return [
            'kode.regex' => 'Kode hanya boleh huruf besar, angka, titik, minus, atau garis bawah.',
            'kodeStandar.in' => 'Kode DICOM tidak dikenal.',
            'kodeStandar.regex' => 'Kode KFA harus berupa 8–12 digit angka.',
            'aeTitle.regex' => 'AE Title hanya boleh huruf besar, angka, spasi, minus, atau garis bawah.',
        ];
    }

    public function jenis(): ?JenisReferensi
    {
        $existing = $this->route('referensi');

        return $existing instanceof RadiologyReference
            ? $existing->jenis
            : JenisReferensi::tryFrom((string) $this->input('jenis'));
    }

    /** @return array<string, mixed> */
    public function toAttributes(): array
    {
        $jenis = $this->jenis();
        $v = $this->validated();
        $kodeStandar = $v['kodeStandar'] ?? null;

        return [
            'kode' => $v['kode'],
            'nama' => trim($v['nama']),
            'keterangan' => $v['keterangan'] ?? null,
            'urutan' => (int) ($v['urutan'] ?? 0),
            'kode_standar' => in_array($jenis, [JenisReferensi::Modalitas, JenisReferensi::LokasiAnatomi, JenisReferensi::BahanKontras], true) ? $kodeStandar : null,
            'display_standar' => match ($jenis) {
                JenisReferensi::Modalitas => DicomModality::display($kodeStandar),
                JenisReferensi::LokasiAnatomi, JenisReferensi::BahanKontras => $kodeStandar ? ($v['displayStandar'] ?? null) : null,
                default => null,
            },
            'parent_id' => $jenis === JenisReferensi::Alat ? (int) $v['modalitasId'] : null,
            'meta' => match ($jenis) {
                JenisReferensi::BahanKontras => ['rute' => $v['rute']],
                JenisReferensi::Alat => array_filter([
                    'merkTipe' => $v['merkTipe'] ?? null,
                    'nomorSeri' => $v['nomorSeri'] ?? null,
                    'aeTitle' => $v['aeTitle'] ?? null,
                ]) ?: null,
                JenisReferensi::Parameter => ['satuan' => trim($v['satuan']), 'tipeInput' => $v['tipeInput']],
                default => null,
            },
        ];
    }
}
