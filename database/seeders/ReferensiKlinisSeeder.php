<?php

namespace Database\Seeders;

use App\Enums\Klinis\KelompokReferensiKlinis as K;
use App\Models\ClinicalReference;
use Illuminate\Database\Seeder;

/**
 * Referensi klinis sistem. Aman diulang: updateOrCreate per (kelompok, kode) hanya menyentuh
 * baris yang didefinisikan di sini (UI hanya-baca, jadi seeder adalah sumber kebenaran).
 *
 * - Observasi vital & nyeri: LOINC + UCUM (Observation category vital-signs).
 * - Zona anatomi: SNOMED CT body structure.
 * - Rute obat: kode rute ATC (http://www.whocc.no/atc) seperti contoh MedicationRequest SATUSEHAT.
 * - Status kesadaran: kode SNOMED sengaja dikosongkan sampai dicocokkan dengan playbook SATUSEHAT.
 * - Triase: acuan lokal.
 */
class ReferensiKlinisSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [
            // [kelompok, kode, nama, deskripsi, satuan, ucum, tampilan, kode_standar, display_standar]
            [K::Kesadaran, 'compos-mentis', 'Compos Mentis', 'Sadar penuh dan orientasi baik'],
            [K::Kesadaran, 'apatis', 'Apatis', 'Respons lambat dan minat berkurang'],
            [K::Kesadaran, 'somnolent', 'Somnolen', 'Cenderung mengantuk, mudah dibangunkan'],
            [K::Kesadaran, 'stupor', 'Sopor / Stupor', 'Respons hanya terhadap rangsang nyeri kuat'],
            [K::Kesadaran, 'coma', 'Koma', 'Tidak sadar dan tidak ada respons rangsang'],
            [K::Kesadaran, 'delirium', 'Delirium', 'Gelisah, disorientasi, dan kacau'],

            [K::ObservasiVital, '8480-6', 'Tekanan darah sistolik', null, 'mmHg', 'mm[Hg]', null, '8480-6', 'Systolic blood pressure'],
            [K::ObservasiVital, '8462-4', 'Tekanan darah diastolik', null, 'mmHg', 'mm[Hg]', null, '8462-4', 'Diastolic blood pressure'],
            [K::ObservasiVital, '8867-4', 'Denyut nadi', null, 'bpm', '/min', null, '8867-4', 'Heart rate'],
            [K::ObservasiVital, '9279-1', 'Frekuensi napas', null, 'x/menit', '/min', null, '9279-1', 'Respiratory rate'],
            [K::ObservasiVital, '8310-5', 'Suhu tubuh', null, '°C', 'Cel', null, '8310-5', 'Body temperature'],
            [K::ObservasiVital, '59408-5', 'Saturasi oksigen (SpO2)', null, '%', '%', null, '59408-5', 'Oxygen saturation in Arterial blood by Pulse oximetry'],
            [K::ObservasiVital, '29463-7', 'Berat badan', null, 'kg', 'kg', null, '29463-7', 'Body weight'],
            [K::ObservasiVital, '8302-2', 'Tinggi badan', null, 'cm', 'cm', null, '8302-2', 'Body height'],
            [K::ObservasiVital, '9843-4', 'Lingkar kepala', null, 'cm', 'cm', null, '9843-4', 'Head Occipital-frontal circumference'],
            [K::ObservasiVital, '8280-0', 'Lingkar perut', null, 'cm', 'cm', null, '8280-0', 'Waist Circumference at umbilicus by Tape measure'],

            [K::Nyeri, '72514-3', 'Skala nyeri NRS 0-10', null, 'skor', '{score}', null, '72514-3', 'Pain severity - 0-10 verbal numeric rating [Score] - Reported'],

            [K::ZonaAnatomi, 'head', 'Kepala', null, null, null, 'Depan / Belakang / Samping', '69536005', 'Head structure'],
            [K::ZonaAnatomi, 'neck', 'Leher', null, null, null, 'Depan / Belakang', '45048000', 'Neck structure'],
            [K::ZonaAnatomi, 'chest', 'Dada', null, null, null, 'Depan', '51185008', 'Thoracic structure'],
            [K::ZonaAnatomi, 'abdomen', 'Perut (Abdomen)', null, null, null, 'Depan', '818983003', 'Abdomen'],
            [K::ZonaAnatomi, 'back', 'Punggung', null, null, null, 'Belakang', '77568009', 'Structure of back of trunk'],
            [K::ZonaAnatomi, 'upper-arm', 'Lengan atas', null, null, null, 'Kanan / Kiri', '40983000', 'Upper arm structure'],
            [K::ZonaAnatomi, 'forearm', 'Lengan bawah', null, null, null, 'Kanan / Kiri', '14975008', 'Forearm structure'],
            [K::ZonaAnatomi, 'thigh', 'Paha', null, null, null, 'Depan / Belakang', '68367000', 'Thigh structure'],
            [K::ZonaAnatomi, 'calf', 'Betis', null, null, null, 'Depan / Belakang', '53840002', 'Structure of calf of leg'],

            [K::RuteObat, 'PO', 'Oral (PO)', 'Diminum melalui mulut', null, null, null, 'O', 'Oral'],
            [K::RuteObat, 'IV', 'Intravena (IV)', 'Pemberian langsung ke pembuluh darah vena', null, null, null, 'P', 'Parenteral'],
            [K::RuteObat, 'IM', 'Intramuskular (IM)', 'Injeksi ke jaringan otot', null, null, null, 'P', 'Parenteral'],
            [K::RuteObat, 'SC', 'Subkutan (SC)', 'Injeksi di bawah jaringan kulit', null, null, null, 'P', 'Parenteral'],

            [K::Triase, 'triase-merah', 'Gawat Darurat (Merah)', 'Ancaman nyawa segera, penanganan 0 menit'],
            [K::Triase, 'triase-kuning', 'Gawat Tidak Darurat (Kuning)', 'Kondisi serius stabil, observasi ketat'],
        ];

        $urutan = [];
        foreach ($rows as $r) {
            [$kelompok, $kode] = $r;
            $urutan[$kelompok->value] = ($urutan[$kelompok->value] ?? 0) + 1;

            ClinicalReference::query()->updateOrCreate(
                ['kelompok' => $kelompok->value, 'kode' => $kode],
                [
                    'nama' => $r[2],
                    'deskripsi' => $r[3] ?? null,
                    'satuan' => $r[4] ?? null,
                    'satuan_ucum' => $r[5] ?? null,
                    'tampilan' => $r[6] ?? null,
                    'kode_standar' => $r[7] ?? null,
                    'display_standar' => $r[8] ?? null,
                    'urutan' => $urutan[$kelompok->value],
                ],
            );
        }
    }
}
