<?php

namespace App\Http\Requests\Farmasi;

use App\Enums\Farmasi\JenisReferensiFarmasi;
use App\Enums\Farmasi\KelasProduk;
use App\Enums\Patient\Penjamin;
use App\Models\PharmacyReference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Daftar master farmasi (referensi, produsen, produk, tarif, riwayat tarif). */
class ListMasterFarmasiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', PharmacyReference::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'jenis' => [$this->routeIs('master-farmasi.referensi.index') ? 'required' : 'prohibited', Rule::enum(JenisReferensiFarmasi::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['aktif', 'nonaktif', 'diarsipkan'])],
            'kelas' => ['nullable', Rule::enum(KelasProduk::class)],
            'kelompok' => ['nullable', Rule::in(['obat', 'bmhp'])], // ekspor produk: obat | non-obat (BMHP + alkes)
            'penjamin' => ['nullable', Rule::enum(Penjamin::class)],
            'jenisPerubahan' => ['nullable', Rule::in(['Tarif Baru', 'Perubahan Tarif', 'Perubahan Status'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ];
    }

    public function term(): string
    {
        return trim((string) $this->validated('q'));
    }

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPage(): int
    {
        return (int) ($this->validated('limit') ?? 10);
    }
}
