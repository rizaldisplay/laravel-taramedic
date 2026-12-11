<?php

namespace Database\Seeders;

use App\Models\LabCategory;
use App\Models\LabSpecimen;
use Illuminate\Database\Seeder;

/**
 * Referensi awal laboratorium: kategori dan spesimen (SNOMED CT untuk SATUSEHAT Specimen.type).
 * Idempoten per kode; tidak menimpa perubahan nama/deskripsi yang sudah dibuat admin.
 * Item pemeriksaan & paket TIDAK di-seed: katalog dan LOINC-nya keputusan klinik.
 */
class LaboratoriumMasterSeeder extends Seeder
{
    public function run(): void
    {
        $kategori = [
            ['CAT-HEM', 'Hematologi', 'Pemeriksaan sel darah, hemoglobin, koagulasi, dan golongan darah.'],
            ['CAT-KIM', 'Kimia Klinik', 'Pemeriksaan metabolik, glukosa, lipid, fungsi hati, dan ginjal.'],
            ['CAT-IMU', 'Imunologi dan Serologi', 'Pemeriksaan antigen, antibodi infeksi, dan penanda serologis.'],
            ['CAT-URI', 'Urinalisis', 'Pemeriksaan makroskopis, kimia carik celup, dan sedimen urin.'],
            ['CAT-FEK', 'Feses', 'Pemeriksaan makroskopis dan mikroskopis tinja.'],
            ['CAT-MIK', 'Mikrobiologi', 'Pewarnaan bakteriologis dan identifikasi mikroorganisme.'],
        ];
        foreach ($kategori as $i => [$kode, $nama, $desk]) {
            LabCategory::query()->firstOrCreate(['kode' => $kode], ['nama' => $nama, 'deskripsi' => $desk, 'urutan' => $i + 1]);
        }

        // kode, nama, wadah, volume, SNOMED CT (Specimen.type), display SNOMED
        $spesimen = [
            ['SPC-EDTA', 'Darah EDTA', 'Tabung tutup ungu (K2/K3 EDTA)', '3 mL', '119297000', 'Blood specimen'],
            ['SPC-SERUM', 'Serum', 'Tabung tutup merah / kuning (SST)', '3 mL', '119364003', 'Serum specimen'],
            ['SPC-LED', 'Darah untuk LED', 'Tabung tutup hitam (Natrium Sitrat 3.8%)', '2 mL', '119297000', 'Blood specimen'],
            ['SPC-URIN', 'Urin Sewaktu', 'Pot urin steril tutup ulir', '15 mL', '122575003', 'Urine specimen'],
            ['SPC-FESES', 'Feses', 'Pot feses bersih bermulut lebar dengan sendok', '5 gram', '119339001', 'Stool specimen'],
            ['SPC-SPUTUM', 'Sputum', 'Pot dahak steril transparan', '3 mL', '119334006', 'Sputum specimen'],
        ];
        foreach ($spesimen as [$kode, $nama, $wadah, $vol, $snomed, $display]) {
            $s = LabSpecimen::query()->firstOrCreate(['kode' => $kode], [
                'nama' => $nama, 'tabung_wadah' => $wadah, 'volume_minimal' => $vol,
            ]);
            // Lengkapi kode SNOMED bila masih kosong (tidak menimpa pilihan admin).
            if (! $s->snomed_code) {
                $s->forceFill(['snomed_code' => $snomed, 'snomed_display' => $display])->save();
            }
        }
    }
}
