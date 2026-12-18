<?php

namespace App\Http\Requests\TransaksiStok;

use App\Enums\Persediaan\JenisTransaksiStok;
use App\Models\StockDocument;
use App\Rules\GudangAktif;
use App\Services\Persediaan\ItemPersediaanService;
use App\Services\Persediaan\TransaksiStokService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /transaksi-stok dan PUT /transaksi-stok/{dokumen}:
 * { jenis (hanya saat buat), area (hanya saat buat), gudang, gudangTujuan? (transfer), tanggal, catatan?, proses? (hanya saat buat),
 *   items[{ produkId, satuan, nomorBatch, tanggalKedaluwarsa? (saldo awal), jumlah?, stokFisik? (opname), hargaSatuan? (saldo awal), alasan? }] }
 * Aturan stok (lot ada, jumlah <= tersedia, kelas produk sesuai area) dicek di TransaksiStokService.
 */
class TransaksiStokRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', StockDocument::class) ?? false;
    }

    private function dokumen(): ?StockDocument
    {
        $d = $this->route('dokumen');

        return $d instanceof StockDocument ? $d : null;
    }

    private function jenis(): ?JenisTransaksiStok
    {
        return $this->dokumen()?->jenis ?? JenisTransaksiStok::tryFrom((string) $this->input('jenis'));
    }

    protected function prepareForValidation(): void
    {
        foreach (['catatan', 'gudangTujuan'] as $k) {
            if (is_string($this->input($k))) {
                $this->merge([$k => trim($this->input($k)) === '' ? null : trim($this->input($k))]);
            }
        }
    }

    public function rules(): array
    {
        $buat = $this->dokumen() === null;
        $jenis = $this->jenis();
        $sa = $jenis === JenisTransaksiStok::SaldoAwal;
        $opname = $jenis === JenisTransaksiStok::Opname;

        return [
            'jenis' => [$buat ? 'required' : 'prohibited', Rule::enum(JenisTransaksiStok::class)],
            'area' => [$buat ? 'required' : 'prohibited', Rule::in(array_keys(ItemPersediaanService::JENIS))],
            'gudang' => ['required', 'string', 'max:100', new GudangAktif($this->dokumen()?->gudang)],
            'gudangTujuan' => [$jenis === JenisTransaksiStok::Transfer ? 'required' : 'prohibited', 'nullable', 'string', 'max:100',
                new GudangAktif($this->dokumen()?->gudang_tujuan)],
            'tanggal' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'catatan' => ['nullable', 'string', 'max:1000'],
            'proses' => [$buat ? 'nullable' : 'prohibited', 'boolean'],
            'items' => ['present', 'array', 'max:'.TransaksiStokService::MAKS_ITEM],
            'items.*.produkId' => ['required', 'integer'],
            'items.*.satuan' => ['required', 'string', 'max:30'],
            'items.*.nomorBatch' => ['required', 'string', 'max:60'],
            'items.*.tanggalKedaluwarsa' => [$sa ? 'required' : 'prohibited', 'nullable', 'date_format:Y-m-d'],
            'items.*.jumlah' => [$opname ? 'prohibited' : 'required', 'nullable', 'integer', 'between:-1000000,1000000'],
            'items.*.stokFisik' => [$opname ? 'required' : 'prohibited', 'nullable', 'integer', 'min:0', 'max:1000000'],
            'items.*.hargaSatuan' => [$sa ? 'nullable' : 'prohibited', 'numeric', 'min:0', 'max:9999999999999'],
            'items.*.alasan' => [$jenis?->wajibAlasan() ? 'required' : 'nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return [
            'jenis' => 'Jenis transaksi', 'area' => 'Area', 'gudang' => 'Gudang', 'gudangTujuan' => 'Gudang tujuan', 'tanggal' => 'Tanggal',
            'catatan' => 'Catatan', 'items' => 'Baris', 'items.*.produkId' => 'Produk', 'items.*.satuan' => 'Satuan',
            'items.*.nomorBatch' => 'Nomor batch', 'items.*.tanggalKedaluwarsa' => 'Tanggal kedaluwarsa', 'items.*.jumlah' => 'Jumlah',
            'items.*.stokFisik' => 'Stok fisik', 'items.*.hargaSatuan' => 'Harga satuan', 'items.*.alasan' => 'Alasan',
        ];
    }

    public function messages(): array
    {
        return [
            'required' => ':attribute wajib diisi.',
            'prohibited' => ':attribute tidak dipakai untuk jenis/aksi ini.',
            'integer' => ':attribute harus berupa angka bulat.',
            'numeric' => ':attribute harus berupa angka.',
            'min' => ':attribute minimal :min.',
            'max' => ':attribute maksimal :max.',
            'between' => ':attribute di luar batas.',
            'date_format' => ':attribute tidak valid.',
            'tanggal.before_or_equal' => 'Tanggal tidak boleh melebihi hari ini.',
            'items.max' => 'Maksimal :max baris per dokumen.',
        ];
    }

    /** @return array<string, mixed> */
    public function kolom(): array
    {
        $v = $this->validated();

        return [
            'jenis' => $v['jenis'] ?? null,
            'area' => $v['area'] ?? null,
            'gudang' => $v['gudang'],
            'gudang_tujuan' => $v['gudangTujuan'] ?? null,
            'tanggal' => $v['tanggal'],
            'catatan' => $v['catatan'] ?? null,
            'items' => array_map(fn (array $i) => [
                'drug_product_id' => (int) $i['produkId'],
                'satuan' => $i['satuan'],
                'nomor_batch' => $i['nomorBatch'],
                'tanggal_kedaluwarsa' => $i['tanggalKedaluwarsa'] ?? null,
                'jumlah' => isset($i['jumlah']) ? (int) $i['jumlah'] : null,
                'stok_fisik' => isset($i['stokFisik']) ? (int) $i['stokFisik'] : null,
                'harga_satuan' => $i['hargaSatuan'] ?? null,
                'alasan' => $i['alasan'] ?? null,
            ], array_values($v['items'] ?? [])),
        ];
    }

    public function proses(): bool
    {
        return (bool) $this->validated('proses', false);
    }
}
