<?php

namespace Database\Seeders;

use App\Enums\Radiologi\JenisReferensi;
use App\Models\RadiologyReference;
use App\Support\Radiologi\DicomModality;
use Illuminate\Database\Seeder;

/**
 * Referensi awal master radiologi. Aman dijalankan ulang: hanya menambah kode yang
 * belum ada (firstOrCreate), tidak menimpa perubahan pengguna.
 *
 * Katalog pemeriksaan & kode LOINC TIDAK diisi di sini: petakan dari terminologi
 * resmi SATUSEHAT/Kemenkes sesuai layanan klinik.
 */
class RadiologiMasterSeeder extends Seeder
{
    public function run(): void
    {
        $data = [
            JenisReferensi::Kategori->value => [
                ['RAD-KONV', 'Radiologi Konvensional (X-Ray)', 'Foto polos & kontras'],
                ['RAD-CT', 'Computed Tomography (CT Scan)', null],
                ['RAD-USG', 'Ultrasonografi (USG)', 'Termasuk Doppler'],
                ['RAD-MAMMO', 'Mammografi', null],
                ['RAD-DENTAL', 'Radiologi Gigi', 'Periapikal & panoramik'],
            ],
            JenisReferensi::Modalitas->value => [
                ['DX', null, null], ['CR', null, null], ['CT', null, null], ['US', null, null],
                ['MG', null, null], ['IO', null, null], ['PX', null, null], ['RF', null, null],
            ],
            JenisReferensi::Proyeksi->value => [
                ['AP', 'Anteroposterior (AP)', 'Sinar dari anterior ke posterior'],
                ['PA', 'Posteroanterior (PA)', 'Sinar dari posterior ke anterior'],
                ['LAT', 'Lateral', 'Proyeksi sisi kanan/kiri'],
                ['OBL', 'Oblique', 'Proyeksi miring'],
                ['AXIAL', 'Aksial', null],
            ],
            JenisReferensi::LokasiAnatomi->value => [
                ['THORAX', 'Thorax', '51185008', 'Thoracic structure'],
                ['ABDOMEN', 'Abdomen', '818983003', 'Abdomen'],
                ['PELVIS', 'Pelvis', '12921003', 'Pelvis structure'],
                ['KEPALA', 'Kepala', '69536005', 'Head structure'],
                ['SKULL', 'Tulang tengkorak', '89546000', 'Bone structure of skull'],
                ['CSPINE', 'Vertebra servikal', '122494005', 'Cervical spine structure'],
                ['TSPINE', 'Vertebra torakal', '122495006', 'Thoracic spine structure'],
                ['LSPINE', 'Vertebra lumbal', '122496007', 'Lumbar spine structure'],
                ['BAHU', 'Bahu', '16982005', 'Shoulder region structure'],
                ['SIKU', 'Siku', '127949000', 'Elbow region structure'],
                ['PERGELANGAN-TANGAN', 'Pergelangan tangan', '74670003', 'Wrist region structure'],
                ['TANGAN', 'Tangan', '85562004', 'Hand structure'],
                ['PANGGUL', 'Panggul (hip)', '29836001', 'Hip region structure'],
                ['LUTUT', 'Lutut', '72696002', 'Knee region structure'],
                ['PERGELANGAN-KAKI', 'Pergelangan kaki', '344001', 'Ankle region structure'],
                ['PAYUDARA', 'Payudara', '76752008', 'Breast structure'],
                ['GINJAL', 'Ginjal', '64033007', 'Kidney structure'],
                ['HATI', 'Hati', '10200004', 'Liver structure'],
            ],
        ];

        foreach ($data as $jenis => $rows) {
            foreach ($rows as $i => $row) {
                $attrs = match ($jenis) {
                    JenisReferensi::Modalitas->value => [
                        'nama' => DicomModality::display($row[0]),
                        'kode_standar' => $row[0],
                        'display_standar' => DicomModality::display($row[0]),
                    ],
                    JenisReferensi::LokasiAnatomi->value => [
                        'nama' => $row[1], 'kode_standar' => $row[2], 'display_standar' => $row[3],
                    ],
                    default => ['nama' => $row[1], 'keterangan' => $row[2]],
                };

                RadiologyReference::query()->firstOrCreate(
                    ['jenis' => $jenis, 'kode' => $row[0]],
                    [...$attrs, 'urutan' => $i + 1, 'is_active' => true],
                );
            }
        }
    }
}
