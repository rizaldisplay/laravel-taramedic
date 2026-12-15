<?php

namespace App\Http\Requests\Farmasi;

use App\Enums\Farmasi\JenisProdukObat;
use App\Enums\Farmasi\KelasProduk;
use App\Enums\Farmasi\RutePemberianObat;
use App\Enums\Masterdata\ProdukObat\StatusFormularium;
use App\Models\PharmacyReference;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST/PUT /master-farmasi/produk. Kode KFA opsional (produk tetap bisa disimpan), tetapi bila diisi harus
 * kode KFA produk 92/93 + 6 digit dan unik. Kode lokal kosong = dibuat otomatis (OBT-0001).
 */
class SaveProdukFarmasiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', PharmacyReference::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        foreach ([
            'kfaCode', 'nama', 'namaGenerik', 'merek', 'bahanAktif', 'kekuatan', 'satuanKekuatan', 'bentukSediaan',
            'golongan', 'kategori', 'nomorRegistrasi', 'satuanDasar',
        ] as $k) {
            if (is_string($this->input($k))) {
                $merge[$k] = trim($this->input($k)) === '' ? null : trim($this->input($k));
            }
        }
        if (is_string($this->input('kodeLokal'))) {
            $kode = preg_replace('/\s+/', '-', strtoupper(trim($this->input('kodeLokal'))));
            $merge['kodeLokal'] = $kode === '' ? null : $kode;
        }
        if ($this->input('produsenId') === '' || $this->input('produsenId') === 0) {
            $merge['produsenId'] = null;
        }
        $this->merge($merge);
    }

    public function rules(): array
    {
        return self::aturan($this->route('produk')?->id);
    }

    /** Aturan validasi; dipakai juga impor CSV per baris. */
    public static function aturan(?int $id): array
    {
        return [
            'kelas' => ['required', Rule::enum(KelasProduk::class)],
            'kfaCode' => ['nullable', 'regex:/^9[23]\d{6}$/', Rule::unique('drug_products', 'kfa_code')->ignore($id)],
            'kodeLokal' => ['nullable', 'regex:/^[A-Z0-9][A-Z0-9-]{1,29}$/', Rule::unique('drug_products', 'kode_lokal')->ignore($id)],
            'nama' => ['required', 'string', 'min:2', 'max:150'],
            'namaGenerik' => ['required', 'string', 'max:150'],
            'merek' => ['nullable', 'string', 'max:150'],
            'bahanAktif' => ['nullable', 'string', 'max:200'],
            'kekuatan' => ['required', 'regex:/^\d+(\.\d+)?$/', 'max:12'],
            'satuanKekuatan' => ['required', 'string', 'max:20'],
            'bentukSediaan' => ['required', 'string', 'max:50'],
            'golongan' => ['nullable', 'string', 'max:60'],
            'kategori' => ['nullable', 'string', 'max:100'],
            'produsenId' => ['nullable', 'integer', Rule::exists('pharmacy_manufacturers', 'id')],
            'statusFormularium' => ['required', Rule::enum(StatusFormularium::class)],
            'jenisProduk' => ['required', Rule::enum(JenisProdukObat::class)],
            'nomorRegistrasi' => ['nullable', 'string', 'max:50'],
            'satuanDasar' => ['required', 'string', 'max:30'],
            'rute' => ['nullable', 'array', 'max:5'],
            'rute.*' => ['string', 'distinct', Rule::enum(RutePemberianObat::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'kfaCode.regex' => 'Kode KFA produk harus 8 digit diawali 92 (virtual) atau 93 (aktual).',
            'kodeLokal.regex' => 'Kode lokal hanya boleh huruf besar, angka, dan tanda hubung (2-30 karakter).',
            'kekuatan.regex' => 'Kekuatan harus berupa angka.',
            'unique' => ':attribute sudah digunakan produk lain.',
            'exists' => ':attribute tidak ditemukan.',
            'max' => ':attribute maksimal :max karakter.',
            'min' => ':attribute minimal :min karakter.',
            'enum' => ':attribute tidak valid.',
        ];
    }

    public function attributes(): array
    {
        return [
            'kelas' => 'Kelas produk', 'kfaCode' => 'Kode KFA', 'kodeLokal' => 'Kode lokal', 'nama' => 'Nama produk',
            'namaGenerik' => 'Nama generik', 'kekuatan' => 'Kekuatan', 'satuanKekuatan' => 'Satuan kekuatan',
            'bentukSediaan' => 'Bentuk sediaan', 'produsenId' => 'Produsen', 'statusFormularium' => 'Status formularium',
            'jenisProduk' => 'Jenis produk obat', 'satuanDasar' => 'Satuan dasar stok', 'rute' => 'Rute pemberian',
        ];
    }

    /** @return array<string, mixed> kolom drug_products (tanpa kode_lokal otomatis & manufacturer) */
    public function toAttributes(): array
    {
        return self::atributDari($this->validated());
    }

    /**
     * @param  array<string, mixed>  $v  data tervalidasi (bentuk payload API)
     * @return array<string, mixed>
     */
    public static function atributDari(array $v): array
    {
        return [
            'kelas' => $v['kelas'],
            'kfa_code' => $v['kfaCode'] ?? null,
            'name' => $v['nama'],
            'generic_name' => $v['namaGenerik'],
            'brand_name' => $v['merek'] ?? null,
            // Kolom lama wajib: zat aktif kosong = nama generik.
            'active_ingredient' => $v['bahanAktif'] ?? $v['namaGenerik'],
            'strength' => $v['kekuatan'],
            'strength_unit' => $v['satuanKekuatan'],
            'dosage_form' => $v['bentukSediaan'],
            'golongan' => $v['golongan'] ?? null,
            'kategori' => $v['kategori'] ?? null,
            'formulary_status' => $v['statusFormularium'],
            'jenis_produk' => $v['jenisProduk'],
            'registration_number' => $v['nomorRegistrasi'] ?? null,
            'satuan_dasar' => $v['satuanDasar'],
            'routes' => array_map(fn (string $r) => [
                'kode' => RutePemberianObat::from($r)->kode(),
                'label' => $r,
            ], array_values($v['rute'] ?? [])),
        ];
    }

    public function kodeLokal(): ?string
    {
        return $this->validated('kodeLokal');
    }

    public function produsenId(): ?int
    {
        $id = $this->validated('produsenId');

        return $id === null ? null : (int) $id;
    }
}
