<?php

namespace App\Support\Fhir;

use App\Enums\Farmasi\JenisProdukObat;
use App\Enums\Farmasi\JenisReferensiFarmasi;
use App\Enums\Farmasi\KelasProduk;
use App\Enums\Farmasi\RutePemberianObat;
use App\Models\DrugProduct;

/**
 * Produk obat -> FHIR R4 `Medication` profil SATUSEHAT.
 *
 * - code: KFA produk (92xxxxxx virtual / 93xxxxxx aktual), system http://sys-ids.kemkes.go.id/kfa.
 * - form: kode medication-form Kemenkes, dicocokkan dari Referensi Farmasi › Bentuk Sediaan (per nama).
 * - ingredient: KFA zat aktif (91xxxxxx) dari Referensi Farmasi › Bahan Aktif (per nama), strength UCUM.
 * - extension medicationType: NC (non-racikan) / SD (racikan).
 *
 * `missing()` = pasti ditolak SATUSEHAT; `warnings()` = sebaiknya dilengkapi. Hanya kelas Obat yang dipetakan.
 * Belum ada pengiriman: Medication dibuat saat resep/dispensing.
 */
final class MedicationFhirMapper
{
    public const SISTEM_UCUM = 'http://unitsofmeasure.org';

    public const SISTEM_DRUG_FORM = 'http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm';

    public const PROFILE = 'https://fhir.kemkes.go.id/r4/StructureDefinition/Medication';

    public const EXT_MEDICATION_TYPE = 'https://fhir.kemkes.go.id/r4/StructureDefinition/MedicationType';

    /** Satuan kekuatan di UI -> kode UCUM. */
    private const UCUM = ['mg' => 'mg', 'mcg' => 'ug', 'g' => 'g', 'ml' => 'mL', 'mg/ml' => 'mg/mL', 'iu' => '[iU]', '%' => '%'];

    /** Satuan dasar -> v3-orderableDrugForm (penyebut kekuatan). */
    private const DRUG_FORM = ['tablet' => ['TAB', 'Tablet'], 'kapsul' => ['CAP', 'Capsule']];

    /**
     * @param  array<string, array{kode: string, nama: string}>  $bahanAktif  nama huruf kecil => referensi aktif
     * @param  array<string, array{kode: string, nama: string}>  $bentukSediaan  nama huruf kecil => referensi aktif
     */
    public function __construct(
        private readonly DrugProduct $produk,
        private readonly array $bahanAktif = [],
        private readonly array $bentukSediaan = [],
    ) {}

    public static function kfaValid(?string $kode): bool
    {
        return $kode !== null && preg_match('/^9[23]\d{6}$/', $kode) === 1;
    }

    public function berlaku(): bool
    {
        return ($this->produk->kelas ?? KelasProduk::Obat->value) === KelasProduk::Obat->value;
    }

    /** @return list<string> */
    public function missing(): array
    {
        if (! $this->berlaku()) {
            return [];
        }
        $out = [];
        if (blank($this->produk->kfa_code)) {
            $out[] = 'Kode KFA produk belum diisi.';
        } elseif (! self::kfaValid($this->produk->kfa_code)) {
            $out[] = 'Kode KFA produk harus 8 digit diawali 92 (virtual) atau 93 (aktual).';
        }
        if (! $this->produk->is_active) {
            $out[] = 'Produk diarsipkan.';
        }

        return $out;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        if (! $this->berlaku()) {
            return [];
        }
        $out = [];
        foreach ($this->zatAktif() as $nama) {
            if (! isset($this->bahanAktif[mb_strtolower($nama)])) {
                $out[] = "Bahan aktif \"{$nama}\" belum ada di Referensi Farmasi › Bahan Aktif (kode KFA 91xxxxxx).";
            }
        }
        if (! isset($this->bentukSediaan[mb_strtolower((string) $this->produk->dosage_form)])) {
            $out[] = "Bentuk sediaan \"{$this->produk->dosage_form}\" belum ada di Referensi Farmasi › Bentuk Sediaan (kode BSxxx).";
        }
        if (filled($this->produk->strength_unit) && $this->ucum() === null) {
            $out[] = "Satuan kekuatan \"{$this->produk->strength_unit}\" belum terpetakan ke UCUM.";
        }
        foreach ($this->rute() as $r) {
            if ($r->atc() === null) {
                $out[] = "Rute {$r->value} tidak punya kode rute ATC; dicatat sebagai teks saat peresepan.";
            }
        }
        if ($this->produk->manufacturer_id === null && blank($this->produk->manufacturer)) {
            $out[] = 'Produsen belum diisi.';
        }

        return $out;
    }

    /** siap | perlu_dilengkapi | tidak_berlaku */
    public function status(): string
    {
        if (! $this->berlaku()) {
            return 'tidak_berlaku';
        }

        return $this->missing() === [] ? 'siap' : 'perlu_dilengkapi';
    }

    /** @return array<string, mixed> */
    public function preview(): array
    {
        $p = $this->produk;
        $org = config('satusehat.organization_id') ?: '<organization_id>';
        $jenis = JenisProdukObat::tryFrom((string) $p->jenis_produk) ?? JenisProdukObat::Generik;
        $bentuk = $this->bentukSediaan[mb_strtolower((string) $p->dosage_form)] ?? null;
        $zat = $this->zatAktif();

        $resource = [
            'resourceType' => 'Medication',
            'meta' => ['profile' => [self::PROFILE]],
            'identifier' => [[
                'system' => "http://sys-ids.kemkes.go.id/medication/{$org}",
                'use' => 'official',
                'value' => $p->kode_lokal,
            ]],
            'code' => ['coding' => [[
                'system' => JenisReferensiFarmasi::SISTEM_KFA,
                'code' => $p->kfa_code ?: '<kode_kfa>',
                'display' => $p->name,
            ]]],
            'status' => $p->is_active ? 'active' : 'inactive',
            'extension' => [[
                'url' => self::EXT_MEDICATION_TYPE,
                'valueCodeableConcept' => ['coding' => [[
                    'system' => JenisProdukObat::SISTEM,
                    ...$jenis->medicationType(),
                ]]],
            ]],
        ];

        $produsen = $p->manufacturerRef?->nama ?? $p->manufacturer;
        if (filled($produsen)) {
            $resource['manufacturer'] = ['display' => $produsen];
        }
        if ($bentuk) {
            $resource['form'] = ['coding' => [[
                'system' => JenisReferensiFarmasi::SISTEM_BENTUK_SEDIAAN,
                'code' => $bentuk['kode'],
                'display' => $bentuk['nama'],
            ]]];
        }

        $resource['ingredient'] = array_map(function (string $nama) use ($zat) {
            $ref = $this->bahanAktif[mb_strtolower($nama)] ?? null;
            $item = [
                'itemCodeableConcept' => ['coding' => [[
                    'system' => JenisReferensiFarmasi::SISTEM_KFA,
                    'code' => $ref['kode'] ?? '<kode_kfa_zat_aktif>',
                    'display' => $ref['nama'] ?? $nama,
                ]]],
                'isActive' => true,
            ];
            // Kekuatan hanya bisa dinyatakan per zat bila produk berisi satu zat aktif.
            if (count($zat) === 1 && ($strength = $this->strength()) !== null) {
                $item['strength'] = $strength;
            }

            return $item;
        }, $zat);

        return $resource;
    }

    /** @return list<string> */
    private function zatAktif(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->produk->active_ingredient))));
    }

    private function ucum(): ?string
    {
        return self::UCUM[mb_strtolower(trim((string) $this->produk->strength_unit))] ?? null;
    }

    /** @return list<RutePemberianObat> */
    private function rute(): array
    {
        return array_values(array_filter(array_map(
            fn ($r) => is_array($r) ? RutePemberianObat::fromKode((string) ($r['kode'] ?? '')) : null,
            $this->produk->routes ?? [],
        )));
    }

    /** @return array<string, mixed>|null */
    private function strength(): ?array
    {
        $ucum = $this->ucum();
        if ($ucum === null || ! is_numeric($this->produk->strength)) {
            return null;
        }
        $strength = ['numerator' => [
            'value' => (float) $this->produk->strength,
            'system' => self::SISTEM_UCUM,
            'code' => $ucum,
            'unit' => $this->produk->strength_unit,
        ]];
        $form = self::DRUG_FORM[mb_strtolower((string) $this->produk->satuan_dasar)] ?? null;
        if ($form) {
            $strength['denominator'] = ['value' => 1, 'system' => self::SISTEM_DRUG_FORM, 'code' => $form[0], 'unit' => $form[1]];
        }

        return $strength;
    }
}
