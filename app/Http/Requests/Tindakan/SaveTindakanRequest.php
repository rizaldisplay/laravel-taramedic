<?php

namespace App\Http\Requests\Tindakan;

use App\Enums\Tindakan\KategoriTindakan;
use App\Enums\Tindakan\StatusMappingTindakan;
use App\Models\Procedure;
use App\Models\SdmkReference;
use App\Services\Tindakan\MasterTindakanService;
use App\Support\Terminology\Icd9cm;
use App\Support\Terminology\Snomed;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Tambah/ubah tindakan. Kode tidak bisa diubah setelah dibuat (dirujuk tarif & tagihan). */
class SaveTindakanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Procedure::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $kosong = fn (string $k) => is_string($this->input($k)) ? (trim($this->input($k)) ?: null) : $this->input($k);
        $merge = [];
        foreach (['icd9cmDisplay', 'kptlCode', 'snomedCode', 'snomedDisplay', 'ringkasan', 'icd9cmVersi'] as $k) {
            if ($this->has($k)) {
                $merge[$k] = $kosong($k);
            }
        }
        if ($this->has('kode')) {
            $merge['kode'] = $kosong('kode') ? strtoupper($kosong('kode')) : null;
        }
        if ($this->has('icd9cmCode')) {
            $merge['icd9cmCode'] = $kosong('icd9cmCode') ? Icd9cm::normalize($kosong('icd9cmCode')) : null;
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        $baru = $this->route('tindakan') === null;

        return [
            'kode' => [$baru ? 'nullable' : 'prohibited', 'string', 'regex:'.MasterTindakanService::POLA_KODE],
            'nama' => ['required', 'string', 'max:255'],
            'kategori' => ['required', Rule::enum(KategoriTindakan::class)],
            'ringkasan' => ['nullable', 'string', 'max:2000'],
            'poliId' => ['nullable', 'integer', Rule::exists('polis', 'id')],
            'profesi' => ['nullable', 'array', 'max:20'],
            'profesi.*' => ['string', Rule::in(SdmkReference::query()->where('type', 'profesi')->pluck('value')->all())],
            'icd9cmCode' => ['nullable', 'string', function (string $a, mixed $v, Closure $fail) {
                if (! Icd9cm::isValid((string) $v)) {
                    $fail('Format ICD-9-CM: 2 digit dengan desimal opsional, mis. 89.7.');
                }
            }],
            'icd9cmVersi' => ['nullable', 'string', 'max:20'],
            'icd9cmDisplay' => ['nullable', 'string', 'max:255'],
            'kptlCode' => ['nullable', 'string', 'max:30'],
            'snomedCode' => ['nullable', 'string', function (string $a, mixed $v, Closure $fail) {
                if (! Snomed::isConceptId((string) $v)) {
                    $fail('Kode SNOMED CT tidak valid (cek digit terakhir).');
                }
            }],
            'snomedDisplay' => ['nullable', 'string', 'max:255'],
            'mappingStatus' => ['sometimes', 'nullable', Rule::enum(StatusMappingTindakan::class)],
            'billable' => ['sometimes', 'boolean'],
            'butuhBmhp' => ['sometimes', 'boolean'],
            'tarifUmum' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'tarifBpjs' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'status' => ['sometimes', Rule::in(['aktif', 'nonaktif'])],
        ];
    }

    public function attributes(): array
    {
        return [
            'kode' => 'kode tindakan', 'nama' => 'nama tindakan', 'poliId' => 'unit/scope',
            'icd9cmCode' => 'kode ICD-9-CM', 'snomedCode' => 'kode SNOMED CT', 'tarifUmum' => 'tarif umum', 'tarifBpjs' => 'tarif BPJS',
        ];
    }

    public function messages(): array
    {
        return ['kode.regex' => 'Kode hanya boleh huruf, angka, titik, strip (maks. 30).'];
    }

    /** @return array<string, mixed> kolom model (hanya field yang dikirim) */
    public function toAttributes(): array
    {
        $v = $this->validated();
        $map = [
            'kode' => 'kode', 'nama' => 'nama', 'kategori' => 'kategori', 'ringkasan' => 'ringkasan', 'poliId' => 'poli_id',
            'profesi' => 'profesi', 'icd9cmCode' => 'icd9cm_code', 'icd9cmVersi' => 'icd9cm_versi',
            'icd9cmDisplay' => 'icd9cm_display', 'kptlCode' => 'kptl_code', 'snomedCode' => 'snomed_code',
            'snomedDisplay' => 'snomed_display', 'mappingStatus' => 'mapping_status', 'billable' => 'billable',
            'butuhBmhp' => 'butuh_bmhp', 'tarifUmum' => 'tarif_umum', 'tarifBpjs' => 'tarif_bpjs',
        ];
        $out = [];
        foreach ($map as $api => $kolom) {
            if (array_key_exists($api, $v)) {
                $out[$kolom] = $v[$api];
            }
        }
        if (array_key_exists('profesi', $out)) {
            $out['profesi'] = array_values(array_unique($out['profesi'] ?? []));
        }
        if (array_key_exists('icd9cm_versi', $out) && $out['icd9cm_versi'] === null) {
            unset($out['icd9cm_versi']); // kolom wajib; kosong = pakai nilai lama/default
        }
        if (isset($v['status'])) {
            $out['aktif'] = $v['status'] === 'aktif';
        }

        return $out;
    }
}
