<?php

namespace App\Services\Farmasi;

use App\Enums\Farmasi\JenisPajak;
use App\Enums\Farmasi\JenisProdukObat;
use App\Enums\Farmasi\KelasProduk;
use App\Enums\Farmasi\PerlakuanPajak;
use App\Enums\Farmasi\RutePemberianObat;
use App\Enums\Farmasi\StatusTarifFarmasi;
use App\Enums\Masterdata\ProdukObat\StatusFormularium;
use App\Enums\Patient\Penjamin;
use App\Exceptions\TarifObatConflictException;
use App\Http\Requests\Farmasi\SaveProdukFarmasiRequest;
use App\Http\Requests\Farmasi\SaveTarifFarmasiRequest;
use App\Http\Resources\Farmasi\TarifFarmasiResource;
use App\Models\DrugPrice;
use App\Models\DrugPriceHistory;
use App\Models\DrugProduct;
use App\Models\PharmacyManufacturer;
use App\Services\AuditLogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Impor/ekspor CSV Master Farmasi (produk obat/BMHP/alkes dan tarif obat).
 *
 * Impor = upsert per baris lewat service yang sama dengan form (validasi, audit, cek tumpang tindih tarif);
 * sel kosong tidak menimpa data lama. Baris gagal dilaporkan, tidak menggagalkan baris lain.
 * Ekspor = CSV streaming dengan kolom = template impor, dilindungi dari formula injection.
 */
final class ImporEksporFarmasiService
{
    public const KOLOM_PRODUK = [
        'kode_lokal', 'kode_kfa', 'kelas', 'nama_produk', 'nama_generik', 'merek', 'bahan_aktif', 'kekuatan',
        'satuan_kekuatan', 'bentuk_sediaan', 'golongan', 'kategori', 'produsen', 'status_formularium',
        'jenis_produk', 'nomor_registrasi', 'satuan_dasar', 'rute', 'status',
    ];

    public const KOLOM_TARIF = [
        'kode_obat', 'nama_obat', 'penjamin', 'satuan', 'tarif', 'diskon_persen', 'pajak_persen', 'jenis_pajak',
        'perlakuan_pajak', 'berlaku_mulai', 'berlaku_sampai', 'sumber', 'catatan', 'status',
    ];

    public function __construct(
        private readonly ProdukFarmasiService $produk,
        private readonly TarifFarmasiService $tarif,
    ) {}

    // ───────────────────────────── Produk ─────────────────────────────

    /**
     * @param  list<array<string, mixed>>  $rows  kunci = nama kolom template
     * @return array{dibuat:int, diperbarui:int, tidakBerubah:int, gagal: list<array{baris:int, kode:string, pesan:string}>}
     */
    public function imporProduk(array $rows, KelasProduk $kelasBawaan, ?int $userId): array
    {
        $hasil = ['dibuat' => 0, 'diperbarui' => 0, 'tidakBerubah' => 0, 'gagal' => []];
        $produsen = PharmacyManufacturer::query()->get(['id', 'kode', 'nama', 'is_active']);

        foreach ($rows as $i => $r) {
            $baris = (int) ($r['baris'] ?? $i + 2);
            $sel = fn (string $k) => trim((string) ($r[$k] ?? ''));
            $kodeLokal = preg_replace('/\s+/', '-', strtoupper($sel('kode_lokal')));
            $kfa = preg_replace('/\D/', '', $sel('kode_kfa'));
            $label = $kodeLokal ?: ($kfa ?: $sel('nama_produk'));

            try {
                $ada = $this->cariProduk($kodeLokal, $kfa);
                $input = $ada ? $this->inputDariProduk($ada) : [
                    'kelas' => $kelasBawaan->value, 'statusFormularium' => StatusFormularium::Formularium->value,
                    'jenisProduk' => JenisProdukObat::Generik->value, 'rute' => [],
                ];

                $isi = function (string $kolom, string $field, ?callable $ubah = null) use ($sel, &$input) {
                    if ($sel($kolom) !== '') {
                        $input[$field] = $ubah ? $ubah($sel($kolom)) : $sel($kolom);
                    }
                };
                $isi('kelas', 'kelas', fn ($v) => $this->enumNilai(KelasProduk::class, $v, 'Kelas'));
                if ($kfa !== '') {
                    $input['kfaCode'] = $kfa;
                }
                if ($kodeLokal !== '') {
                    $input['kodeLokal'] = $kodeLokal;
                }
                $isi('nama_produk', 'nama');
                $isi('nama_generik', 'namaGenerik');
                $isi('merek', 'merek');
                $isi('bahan_aktif', 'bahanAktif');
                $isi('kekuatan', 'kekuatan', fn ($v) => str_replace(',', '.', $v));
                $isi('satuan_kekuatan', 'satuanKekuatan');
                $isi('bentuk_sediaan', 'bentukSediaan');
                $isi('golongan', 'golongan');
                $isi('kategori', 'kategori');
                $isi('produsen', 'produsenId', fn ($v) => $this->cariProdusen($produsen, $v));
                $isi('status_formularium', 'statusFormularium', fn ($v) => $this->statusFormularium($v));
                $isi('jenis_produk', 'jenisProduk', fn ($v) => $this->enumNilai(JenisProdukObat::class, $v, 'Jenis produk'));
                $isi('nomor_registrasi', 'nomorRegistrasi');
                $isi('satuan_dasar', 'satuanDasar');
                $isi('rute', 'rute', fn ($v) => $this->rute($v));
                $input['namaGenerik'] ??= $input['nama'] ?? null;

                $aktif = match (mb_strtolower($sel('status'))) {
                    '' => null,
                    'aktif' => true,
                    'diarsipkan', 'nonaktif', 'arsip' => false,
                    default => $this->gagal('Status harus aktif atau diarsipkan.'),
                };

                $v = $this->validasi($input, SaveProdukFarmasiRequest::aturan($ada?->id), new SaveProdukFarmasiRequest);
                $hasilSimpan = $this->produk->simpan(
                    $ada, SaveProdukFarmasiRequest::atributDari($v), $v['kodeLokal'] ?? null,
                    isset($v['produsenId']) ? (int) $v['produsenId'] : null, $userId,
                );
                $berubah = array_diff(array_keys($hasilSimpan->getChanges()), ['updated_at', 'updated_by']) !== [];
                if ($aktif !== null && $hasilSimpan->is_active !== $aktif) {
                    $this->produk->status($hasilSimpan, $aktif, $userId);
                    $berubah = true;
                }

                $ada === null ? $hasil['dibuat']++ : ($berubah ? $hasil['diperbarui']++ : $hasil['tidakBerubah']++);
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $baris, 'kode' => mb_substr((string) $label, 0, 40), 'pesan' => (string) collect($e->errors())->flatten()->first()];
            }
        }

        AuditLogService::record($userId, 'farmasi.produk.import', 'Impor CSV produk farmasi', null, [...$hasil, 'gagal' => count($hasil['gagal'])]);

        return $hasil;
    }

    /** @param array{q?: string, kelas?: ?string, kelompok?: ?string, status?: ?string} $f */
    public function eksporProduk(array $f): StreamedResponse
    {
        $query = DrugProduct::query()->with('manufacturerRef:id,kode,nama')
            ->when(($f['q'] ?? '') !== '', fn (Builder $q) => $q->search($f['q']))
            ->when($f['kelas'] ?? null, fn (Builder $q, string $k) => $q->where('kelas', $k))
            ->when(($f['kelompok'] ?? null) === 'obat', fn (Builder $q) => $q->where('kelas', KelasProduk::Obat->value))
            ->when(($f['kelompok'] ?? null) === 'bmhp', fn (Builder $q) => $q->where('kelas', '!=', KelasProduk::Obat->value))
            ->when($f['status'] ?? null, fn (Builder $q, string $s) => $q->where('is_active', $s === 'aktif'))
            ->orderBy('name')->orderBy('id');

        return $this->csv('produk-farmasi.csv', self::KOLOM_PRODUK, $query, fn (DrugProduct $p) => [
            $p->kode_lokal, $p->kfa_code, $p->kelas, $p->name, $p->generic_name, $p->brand_name, $p->active_ingredient,
            $p->strength, $p->strength_unit, $p->dosage_form, $p->golongan, $p->kategori,
            $p->manufacturerRef?->kode ?? $p->manufacturer, $p->formulary_status->value, $p->jenis_produk,
            $p->registration_number, $p->satuan_dasar,
            collect($p->routes ?? [])->map(fn ($r) => is_array($r) ? ($r['label'] ?? null) : null)->filter()->implode('|'),
            $p->is_active ? 'aktif' : 'diarsipkan',
        ]);
    }

    // ───────────────────────────── Tarif ─────────────────────────────

    /**
     * Kunci baris = kode obat + penjamin + satuan + berlaku mulai: sama -> diubah, selain itu tarif baru.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{dibuat:int, diperbarui:int, tidakBerubah:int, gagal: list<array{baris:int, kode:string, pesan:string}>}
     */
    public function imporTarif(array $rows, ?int $userId): array
    {
        $hasil = ['dibuat' => 0, 'diperbarui' => 0, 'tidakBerubah' => 0, 'gagal' => []];
        $kodeSemua = collect($rows)->map(fn ($r) => strtoupper(trim((string) ($r['kode_obat'] ?? ''))))->filter()->unique()->values();
        $produkPerKode = DrugProduct::query()->whereIn('kode_lokal', $kodeSemua)->get(['id', 'kode_lokal', 'satuan_dasar'])->keyBy('kode_lokal');

        foreach ($rows as $i => $r) {
            $baris = (int) ($r['baris'] ?? $i + 2);
            $sel = fn (string $k) => trim((string) ($r[$k] ?? ''));
            $kode = strtoupper($sel('kode_obat'));

            try {
                $kode !== '' || $this->gagal('Kode obat kosong.');
                $produk = $produkPerKode->get($kode) ?? $this->gagal("Produk dengan kode {$kode} tidak ditemukan.");
                $penjamin = $this->penjamin($sel('penjamin'));
                $satuan = $sel('satuan') ?: ($produk->satuan_dasar ?? '');
                $mulai = $sel('berlaku_mulai') !== '' ? $this->tanggal($sel('berlaku_mulai'), 'Berlaku mulai') : null;

                $ada = $mulai === null ? null : DrugPrice::query()
                    ->where('drug_product_id', $produk->id)->where('penjamin', $penjamin)
                    ->whereRaw('LOWER(TRIM(satuan)) = ?', [mb_strtolower($satuan)])
                    ->whereDate('berlaku_mulai', $mulai)->first();

                $input = $ada ? $this->inputDariTarif($ada) : [
                    'diskonPersen' => 0, 'pajakPersen' => 0, 'jenisPajak' => JenisPajak::None->value,
                    'perlakuanPajak' => PerlakuanPajak::DiLuarPendapatan->value, 'status' => StatusTarifFarmasi::Aktif->value,
                ];
                $input = [...$input, 'produkId' => $produk->id, 'penjamin' => $penjamin, 'satuan' => $satuan];
                if ($mulai !== null) {
                    $input['berlakuMulai'] = $mulai;
                }
                if ($sel('tarif') !== '') {
                    $angka = preg_replace('/[^\d]/', '', $sel('tarif'));
                    $angka !== '' || $this->gagal('Tarif harus berupa angka.');
                    $input['tarif'] = (int) $angka;
                }
                foreach (['diskon_persen' => 'diskonPersen', 'pajak_persen' => 'pajakPersen'] as $kolom => $field) {
                    if ($sel($kolom) !== '') {
                        $input[$field] = str_replace([',', '%'], ['.', ''], $sel($kolom));
                    }
                }
                if ($sel('jenis_pajak') !== '') {
                    $j = mb_strtolower($sel('jenis_pajak'));
                    $input['jenisPajak'] = str_starts_with($j, 'ppn') ? 'ppn' : (str_starts_with($j, 'pph') ? 'pph' : $j);
                }
                if ($sel('perlakuan_pajak') !== '') {
                    $input['perlakuanPajak'] = $this->enumNilai(PerlakuanPajak::class, $sel('perlakuan_pajak'), 'Perlakuan pajak');
                }
                if ($sel('berlaku_sampai') !== '') {
                    $input['berlakuSampai'] = $this->tanggal($sel('berlaku_sampai'), 'Berlaku sampai');
                }
                foreach (['sumber' => 'sumber', 'catatan' => 'catatan'] as $kolom => $field) {
                    if ($sel($kolom) !== '') {
                        $input[$field] = $sel($kolom);
                    }
                }
                if ($sel('status') !== '') {
                    $input['status'] = $this->enumNilai(StatusTarifFarmasi::class, $sel('status'), 'Status');
                }

                $v = $this->validasi($input, (new SaveTarifFarmasiRequest)->rules(), new SaveTarifFarmasiRequest);
                $status = StatusTarifFarmasi::from($v['status'] ?? StatusTarifFarmasi::Aktif->value);
                $attrs = SaveTarifFarmasiRequest::atributDari($v);

                if ($ada === null) {
                    $this->tarif->buat($attrs, $status, $userId);
                    $hasil['dibuat']++;
                } else {
                    $sebelum = DrugPriceHistory::query()->where('drug_price_id', $ada->id)->count();
                    $this->tarif->ubah($ada, $attrs, $status, $userId);
                    DrugPriceHistory::query()->where('drug_price_id', $ada->id)->count() > $sebelum
                        ? $hasil['diperbarui']++ : $hasil['tidakBerubah']++;
                }
            } catch (ValidationException $e) {
                $hasil['gagal'][] = ['baris' => $baris, 'kode' => mb_substr($kode, 0, 40), 'pesan' => (string) collect($e->errors())->flatten()->first()];
            } catch (TarifObatConflictException $e) {
                $hasil['gagal'][] = ['baris' => $baris, 'kode' => mb_substr($kode, 0, 40), 'pesan' => $e->getMessage()];
            }
        }

        AuditLogService::record($userId, 'farmasi.tarif.import', 'Impor CSV tarif obat', null, [...$hasil, 'gagal' => count($hasil['gagal'])]);

        return $hasil;
    }

    /** @param array{q?: string, penjamin?: ?string, status?: ?string} $f */
    public function eksporTarif(array $f): StreamedResponse
    {
        $query = DrugPrice::query()->with('product:id,name,kode_lokal')
            ->when(($f['q'] ?? '') !== '', fn (Builder $q) => $q->search($f['q']))
            ->when($f['penjamin'] ?? null, fn (Builder $q, string $p) => $q->where('penjamin', $p))
            ->when($f['status'] ?? null, fn (Builder $q, string $s) => match ($s) {
                'aktif' => $q->where('is_active', true),
                'nonaktif' => $q->where('is_active', false)->whereNull('diarsipkan_at'),
                default => $q->whereNotNull('diarsipkan_at'),
            })
            ->orderBy(DrugProduct::select('name')->whereColumn('drug_products.id', 'drug_prices.drug_product_id'))
            ->orderBy('penjamin')->orderBy('satuan')->orderByDesc('berlaku_mulai')->orderBy('id');

        return $this->csv('tarif-obat.csv', self::KOLOM_TARIF, $query, fn (DrugPrice $t) => [
            $t->product->kode_lokal, $t->product->name, $t->penjamin->value, $t->satuan, (int) $t->tarif,
            (float) $t->diskon_persen, (float) $t->pajak_persen, $t->jenis_pajak, $t->perlakuan_pajak,
            substr((string) $t->berlaku_mulai, 0, 10),
            $t->berlaku_sampai ? substr((string) $t->berlaku_sampai, 0, 10) : '',
            $t->sumber, $t->catatan, TarifFarmasiResource::statusOf($t),
        ]);
    }

    // ───────────────────────────── Bantuan ─────────────────────────────

    private function csv(string $nama, array $header, Builder $query, callable $baris): StreamedResponse
    {
        // Sel diawali = + - @ dianggap rumus oleh Excel: beri awalan apostrof.
        $aman = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($header, $query, $baris, $aman) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header);
            $query->lazy(500)->each(fn ($m) => fputcsv($out, array_map($aman, $baris($m))));
            fclose($out);
        }, $nama, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function validasi(array $input, array $rules, FormRequest $req): array
    {
        return Validator::make($input, $rules, $req->messages(), $req->attributes())->validate();
    }

    private function cariProduk(string $kodeLokal, string $kfa): ?DrugProduct
    {
        if ($kodeLokal !== '' && ($p = DrugProduct::query()->where('kode_lokal', $kodeLokal)->first())) {
            return $p;
        }

        return $kfa !== '' ? DrugProduct::query()->where('kfa_code', $kfa)->first() : null;
    }

    /** @return array<string, mixed> data produk lama dalam bentuk payload API */
    private function inputDariProduk(DrugProduct $p): array
    {
        return [
            'kelas' => $p->kelas, 'kfaCode' => $p->kfa_code, 'kodeLokal' => $p->kode_lokal, 'nama' => $p->name,
            'namaGenerik' => $p->generic_name, 'merek' => $p->brand_name, 'bahanAktif' => $p->active_ingredient,
            'kekuatan' => $p->strength, 'satuanKekuatan' => $p->strength_unit, 'bentukSediaan' => $p->dosage_form,
            'golongan' => $p->golongan, 'kategori' => $p->kategori, 'produsenId' => $p->manufacturer_id,
            'statusFormularium' => $p->formulary_status->value, 'jenisProduk' => $p->jenis_produk,
            'nomorRegistrasi' => $p->registration_number, 'satuanDasar' => $p->satuan_dasar,
            'rute' => collect($p->routes ?? [])->map(fn ($r) => is_array($r) ? ($r['label'] ?? null) : null)
                ->filter(fn ($l) => RutePemberianObat::tryFrom((string) $l) !== null)->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function inputDariTarif(DrugPrice $t): array
    {
        return [
            'tarif' => (int) $t->tarif, 'diskonPersen' => (float) $t->diskon_persen, 'pajakPersen' => (float) $t->pajak_persen,
            'jenisPajak' => $t->jenis_pajak, 'perlakuanPajak' => $t->perlakuan_pajak,
            'berlakuMulai' => substr((string) $t->berlaku_mulai, 0, 10),
            'berlakuSampai' => $t->berlaku_sampai ? substr((string) $t->berlaku_sampai, 0, 10) : null,
            'sumber' => $t->sumber, 'catatan' => $t->catatan, 'status' => TarifFarmasiResource::statusOf($t),
        ];
    }

    /** Kode MFR-xxxxxx atau nama produsen (tanpa membedakan huruf besar/kecil); "-" = tanpa produsen. */
    private function cariProdusen(Collection $produsen, string $v): ?int
    {
        if ($v === '-') {
            return null;
        }
        $kecil = mb_strtolower($v);
        $m = $produsen->first(fn (PharmacyManufacturer $m) => mb_strtolower($m->kode) === $kecil)
            ?? $produsen->first(fn (PharmacyManufacturer $m) => mb_strtolower($m->nama) === $kecil);

        return $m?->id ?? $this->gagal("Produsen \"{$v}\" tidak ditemukan di master Produsen.");
    }

    private function statusFormularium(string $v): string
    {
        $norm = str_replace([' ', '_'], '-', mb_strtolower($v));

        return match ($norm) {
            'formularium' => StatusFormularium::Formularium->value,
            'non-formularium', 'nonformularium' => StatusFormularium::NonFormularium->value,
            'perlu-persetujuan' => StatusFormularium::PerluPersetujuan->value,
            default => $this->gagal('Status formularium harus Formularium, Non-Formularium, atau Perlu Persetujuan.'),
        };
    }

    /** "Oral|Intravena" atau kode "PO;IV". @return list<string> */
    private function rute(string $v): array
    {
        return collect(preg_split('/[|;,\/]+/', $v))->map(fn ($x) => trim($x))->filter()->map(function (string $x) {
            foreach (RutePemberianObat::cases() as $r) {
                if (mb_strtolower($r->value) === mb_strtolower($x) || mb_strtolower($r->kode()) === mb_strtolower($x)) {
                    return $r->value;
                }
            }

            return $this->gagal("Rute \"{$x}\" tidak dikenal (Oral, Intravena, Intramuskular, Topikal, Inhalasi).");
        })->unique()->values()->all();
    }

    private function penjamin(string $v): string
    {
        $k = mb_strtolower($v);

        return match (true) {
            $k === '' => $this->gagal('Penjamin kosong.'),
            $k === 'umum' => Penjamin::Umum->value,
            str_starts_with($k, 'bpjs') => Penjamin::Bpjs->value,
            str_starts_with($k, 'asuransi') => Penjamin::AsuransiSwasta->value,
            default => $this->gagal('Penjamin harus Umum, BPJS Kesehatan, atau Asuransi Swasta.'),
        };
    }

    /** YYYY-MM-DD atau DD/MM/YYYY (format tanggal Excel Indonesia). */
    private function tanggal(string $v, string $label): string
    {
        if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/', $v, $m)) {
            $v = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))
            || $this->gagal("{$label} harus tanggal YYYY-MM-DD atau DD/MM/YYYY.");

        return $v;
    }

    /** @param class-string<\BackedEnum> $enum */
    private function enumNilai(string $enum, string $v, string $label): string
    {
        foreach ($enum::cases() as $c) {
            if (mb_strtolower((string) $c->value) === mb_strtolower($v)) {
                return (string) $c->value;
            }
        }

        return $this->gagal("{$label} \"{$v}\" tidak valid.");
    }

    private function gagal(string $pesan): never
    {
        throw ValidationException::withMessages(['baris' => $pesan]);
    }
}
