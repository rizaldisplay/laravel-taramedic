<?php

namespace App\Http\Requests\Farmasi;

use App\Enums\Farmasi\KelasProduk;
use App\Models\PharmacyReference;
use App\Services\Farmasi\ImporEksporFarmasiService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /master-farmasi/produk/import dan /tarif/import: batch CSV (maks 500 baris, frontend memecah file).
 * Validasi isi per baris dilakukan di service agar baris yang gagal dilaporkan tanpa menggagalkan batch.
 */
class ImportFarmasiRequest extends FormRequest
{
    public const MAKS_BARIS = 500;

    public function authorize(): bool
    {
        return $this->user()?->can('manage', PharmacyReference::class) ?? false;
    }

    public function rules(): array
    {
        $kolom = $this->routeIs('master-farmasi.produk.import')
            ? ImporEksporFarmasiService::KOLOM_PRODUK
            : ImporEksporFarmasiService::KOLOM_TARIF;

        return [
            'kelas' => ['nullable', Rule::enum(KelasProduk::class)],
            'rows' => ['required', 'array', 'min:1', 'max:'.self::MAKS_BARIS],
            'rows.*' => ['array'],
            'rows.*.baris' => ['nullable', 'integer', 'min:1'],
            ...collect($kolom)->mapWithKeys(fn (string $k) => ["rows.*.$k" => ['nullable', 'string', 'max:2000']])->all(),
        ];
    }

    public function messages(): array
    {
        return [
            'rows.required' => 'File tidak berisi baris data.',
            'rows.max' => 'Maksimal :max baris per permintaan.',
        ];
    }

    /** @return list<array<string, mixed>> hanya kolom template yang dikenal */
    public function rows(): array
    {
        return array_values($this->validated('rows'));
    }
}
