<?php

namespace App\Http\Requests\AlatReusable;

use App\Enums\Persediaan\JenisEventAlat;
use App\Enums\Persediaan\StatusAlat;
use App\Models\MedicalAsset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /alat-reusable/{alat}/event { jenis, lokasi, status, keterangan?, kalibrasiBerikutnya? (event kalibrasi) } */
class EventAlatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('recordEvent', MedicalAsset::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        foreach (['lokasi', 'keterangan'] as $k) {
            if (is_string($this->input($k))) {
                $this->merge([$k => trim($this->input($k)) === '' ? null : trim($this->input($k))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'jenis' => ['required', Rule::in(array_map(fn (JenisEventAlat $j) => $j->value, JenisEventAlat::manual()))],
            'lokasi' => ['required', 'string', 'max:120'],
            'status' => ['required', Rule::enum(StatusAlat::class)],
            'keterangan' => ['nullable', 'string', 'max:500'],
            'kalibrasiBerikutnya' => ['nullable', 'date_format:Y-m-d', 'after:today'],
        ];
    }

    public function attributes(): array
    {
        return ['jenis' => 'Jenis event', 'lokasi' => 'Lokasi', 'status' => 'Status', 'keterangan' => 'Keterangan', 'kalibrasiBerikutnya' => 'Kalibrasi berikutnya'];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'max' => ':attribute maksimal :max karakter.',
            'in' => ':attribute tidak valid.',
            'enum' => ':attribute tidak valid.',
            'date_format' => ':attribute tidak valid.',
            'kalibrasiBerikutnya.after' => 'Kalibrasi berikutnya harus setelah hari ini.',
        ];
    }

    /** @return array{jenis: string, lokasi: string, status: string, keterangan: ?string, kalibrasi_berikutnya: ?string} */
    public function kolom(): array
    {
        $v = $this->validated();

        return [
            'jenis' => $v['jenis'], 'lokasi' => $v['lokasi'], 'status' => $v['status'],
            'keterangan' => $v['keterangan'] ?? null, 'kalibrasi_berikutnya' => $v['kalibrasiBerikutnya'] ?? null,
        ];
    }
}
