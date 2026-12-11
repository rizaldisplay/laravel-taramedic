<?php

namespace App\Http\Requests\Laboratorium;

use App\Enums\Laboratorium\JenisHasilLab;
use App\Enums\Laboratorium\StatusPemetaanLoinc;
use App\Models\LabCategory;
use App\Models\LabSpecimen;
use App\Models\LabTest;
use App\Services\Laboratorium\MasterLaboratoriumService;
use App\Support\Terminology\Loinc;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Tambah/ubah item pemeriksaan. Kode tidak bisa diubah setelah dibuat (dirujuk order & hasil). */
class SavePemeriksaanLabRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', LabTest::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if (is_string($this->input('kode'))) {
            $merge['kode'] = MasterLaboratoriumService::normalKode($this->input('kode')) ?: null;
        }
        foreach (['nama', 'deskripsi', 'metode', 'satuan', 'loincCode', 'loincDisplay'] as $k) {
            if (is_string($this->input($k))) {
                $merge[$k] = trim($this->input($k)) ?: null;
            }
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        /** @var LabTest|null $lama */
        $lama = $this->route('pemeriksaan');

        // Kategori/spesimen nonaktif hanya boleh bila memang sudah terpasang sebelumnya.
        $aktif = fn (string $model, ?int $sekarang, string $label) => function (string $a, mixed $v, Closure $fail) use ($model, $sekarang, $label) {
            /** @var Model|null $m */
            $m = $model::query()->find($v);
            if (! $m) {
                $fail("{$label} tidak ditemukan.");
            } elseif (! $m->is_active && (int) $v !== $sekarang) {
                $fail("{$label} {$m->nama} sudah nonaktif.");
            }
        };

        return [
            'kode' => [$lama ? 'prohibited' : 'required', 'string', 'regex:'.MasterLaboratoriumService::POLA_KODE],
            'nama' => ['required', 'string', 'max:200'],
            'deskripsi' => ['nullable', 'string', 'max:2000'],
            'kategoriId' => ['required', 'integer', $aktif(LabCategory::class, $lama?->lab_category_id, 'Kategori')],
            'spesimenId' => ['required', 'integer', $aktif(LabSpecimen::class, $lama?->lab_specimen_id, 'Spesimen')],
            'jenisHasil' => ['required', Rule::enum(JenisHasilLab::class)],
            'metode' => ['nullable', 'string', 'max:150'],
            'waktuMenit' => ['required', 'integer', 'between:0,10080'],
            'tampilPermintaan' => ['sometimes', 'boolean'],
            'satuan' => ['nullable', 'string', 'max:30'],
            'loincCode' => ['nullable', 'string', function (string $a, mixed $v, Closure $fail) {
                if (! Loinc::isValid((string) $v)) {
                    $fail('Kode LOINC tidak valid (format 12345-6, cek digit terakhir).');
                }
            }],
            'loincDisplay' => ['nullable', 'string', 'max:255'],
            'loincStatus' => ['sometimes', 'nullable', Rule::enum(StatusPemetaanLoinc::class)],
            'status' => ['sometimes', Rule::in(['aktif', 'nonaktif'])],
        ];
    }

    public function attributes(): array
    {
        return [
            'kode' => 'kode internal', 'nama' => 'nama pemeriksaan', 'kategoriId' => 'kategori', 'spesimenId' => 'spesimen',
            'jenisHasil' => 'jenis hasil', 'waktuMenit' => 'waktu penyelesaian', 'loincCode' => 'kode LOINC',
        ];
    }

    public function messages(): array
    {
        return ['kode.regex' => 'Kode hanya boleh huruf, angka, titik, strip, garis bawah (maks. 40).'];
    }

    /** @return array<string, mixed> kolom model (hanya field yang dikirim) */
    public function toAttributes(): array
    {
        $v = $this->validated();
        $map = [
            'kode' => 'kode', 'nama' => 'nama', 'deskripsi' => 'deskripsi', 'kategoriId' => 'lab_category_id',
            'spesimenId' => 'lab_specimen_id', 'jenisHasil' => 'jenis_hasil', 'metode' => 'metode', 'waktuMenit' => 'waktu_menit',
            'tampilPermintaan' => 'tampil_permintaan', 'satuan' => 'satuan', 'loincCode' => 'loinc_code',
            'loincDisplay' => 'loinc_display', 'loincStatus' => 'loinc_status',
        ];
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
