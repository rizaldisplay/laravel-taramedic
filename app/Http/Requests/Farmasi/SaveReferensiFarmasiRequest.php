<?php

namespace App\Http\Requests\Farmasi;

use App\Enums\Farmasi\JenisReferensiFarmasi;
use App\Models\PharmacyReference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST/PUT /master-farmasi/referensi. `jenis` hanya saat membuat (tidak bisa diubah).
 * Kode dinormalkan huruf besar (spasi -> "-"); pola kode per jenis lihat JenisReferensiFarmasi::polaKode().
 */
class SaveReferensiFarmasiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', PharmacyReference::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if (is_string($this->input('kode'))) {
            $merge['kode'] = preg_replace('/\s+/', '-', strtoupper(trim($this->input('kode'))));
        }
        foreach (['nama', 'keterangan', 'kategori', 'bentukSediaan', 'ringkasanBahan', 'cakupan'] as $k) {
            if (is_string($this->input($k))) {
                $merge[$k] = trim($this->input($k)) === '' ? null : trim($this->input($k));
            }
        }
        $this->merge($merge);
    }

    public function jenis(): JenisReferensiFarmasi
    {
        $ref = $this->route('referensi');

        return $ref instanceof PharmacyReference
            ? $ref->jenis
            : JenisReferensiFarmasi::from((string) $this->input('jenis'));
    }

    public function rules(): array
    {
        $ref = $this->route('referensi');
        $jenis = $ref instanceof PharmacyReference ? $ref->jenis : JenisReferensiFarmasi::tryFrom((string) $this->input('jenis'));

        return [
            'jenis' => [$ref ? 'nullable' : 'required', Rule::enum(JenisReferensiFarmasi::class)],
            'kode' => [
                'required', 'string', 'max:40',
                $jenis ? 'regex:'.$jenis->polaKode() : 'nullable',
                Rule::unique('pharmacy_references', 'kode')->where('jenis', $jenis?->value)->ignore($ref?->id),
            ],
            'nama' => ['required', 'string', 'max:255'],
            'keterangan' => ['nullable', 'string', 'max:2000'],
            'kategori' => ['nullable', 'string', 'max:60'],
            'bentukSediaan' => ['nullable', 'string', 'max:60'],
            'ringkasanBahan' => ['nullable', 'string', 'max:255'],
            'cakupan' => ['nullable', 'string', 'max:255'],
            'approvalRequired' => ['nullable', 'boolean'],
            'doubleCheckRequired' => ['nullable', 'boolean'],
            'aktif' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'kode.regex' => $this->jenisAman()?->pesanPolaKode() ?? 'Format kode tidak valid.',
            'kode.unique' => 'Kode sudah dipakai pada jenis referensi ini.',
            'required' => ':attribute wajib diisi.',
            'max' => ':attribute maksimal :max karakter.',
        ];
    }

    public function attributes(): array
    {
        return ['kode' => 'Kode', 'nama' => 'Nama', 'jenis' => 'Kategori', 'keterangan' => 'Keterangan'];
    }

    /** @return array<string, mixed> */
    public function toAttributes(): array
    {
        $jenis = $this->jenis();
        $v = $this->validated();
        $meta = match ($jenis) {
            JenisReferensiFarmasi::Formularium => [
                'approvalRequired' => (bool) ($v['approvalRequired'] ?? false),
                'cakupan' => $v['cakupan'] ?? null,
            ],
            JenisReferensiFarmasi::ObatKhusus => [
                'kategori' => $v['kategori'] ?? null,
                'approvalRequired' => (bool) ($v['approvalRequired'] ?? false),
                'doubleCheckRequired' => (bool) ($v['doubleCheckRequired'] ?? false),
            ],
            JenisReferensiFarmasi::TemplateRacikan => [
                'kategori' => $v['kategori'] ?? null,
                'bentukSediaan' => $v['bentukSediaan'] ?? null,
                'ringkasanBahan' => $v['ringkasanBahan'] ?? null,
            ],
            default => null,
        };

        return [
            'kode' => $v['kode'],
            'nama' => $v['nama'],
            'keterangan' => $v['keterangan'] ?? null,
            'meta' => $meta,
        ];
    }

    private function jenisAman(): ?JenisReferensiFarmasi
    {
        $ref = $this->route('referensi');

        return $ref instanceof PharmacyReference ? $ref->jenis : JenisReferensiFarmasi::tryFrom((string) $this->input('jenis'));
    }
}
