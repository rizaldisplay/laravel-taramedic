<?php

namespace Database\Seeders;

use App\Enums\Farmasi\JenisReferensiFarmasi as J;
use App\Models\PharmacyReference;
use Illuminate\Database\Seeder;

/**
 * Referensi awal Master Farmasi. Aman dijalankan ulang: hanya menambah kode yang belum ada
 * (firstOrCreate), tidak menimpa perubahan pengguna.
 *
 * Bahan aktif (KFA 91xxxxxx) dan bentuk sediaan (medication-form BSxxx) TIDAK diisi di sini:
 * masukkan dari terminologi resmi SATUSEHAT/KFA agar kodenya valid.
 */
class FarmasiMasterSeeder extends Seeder
{
    public function run(): void
    {
        $data = [
            J::RutePemberian->value => [
                ['PO', 'Oral', 'Pemberian obat melalui mulut / saluran cerna.'],
                ['IV', 'Intravena', 'Pemberian langsung ke dalam pembuluh darah vena.'],
                ['IM', 'Intramuskular', 'Penyuntikan langsung ke jaringan otot.'],
                ['TOP', 'Topikal', 'Aplikasi lokal pada permukaan kulit atau mukosa.'],
                ['INH', 'Inhalasi', 'Pemberian melalui saluran pernapasan.'],
            ],
            J::Signa->value => [
                ['1X1', 'Sehari 1 kali 1', 'Aturan pakai 1 kali sehari sebanyak 1 unit takaran.'],
                ['2X1', 'Sehari 2 kali 1', 'Aturan pakai setiap 12 jam sebanyak 1 unit takaran.'],
                ['3X1', 'Sehari 3 kali 1', 'Aturan pakai setiap 8 jam sebanyak 1 unit takaran.'],
                ['3X1-PC', 'Sehari 3 kali 1 (Sesudah Makan)', 'Diminum 15–30 menit setelah makan.'],
                ['PRN', 'Bila perlu (Pro Re Nata)', 'Digunakan hanya saat muncul gejala klinis.'],
            ],
            J::Satuan->value => [
                ['TAB', 'Tablet', 'Satuan dispensing per tablet.'],
                ['CAP', 'Kapsul', 'Satuan dispensing per kapsul.'],
                ['KAPLET', 'Kaplet', null],
                ['BTL', 'Botol', 'Satuan sediaan cair dalam botol.'],
                ['AMP', 'Ampul', 'Satuan sediaan injeksi dosis tunggal.'],
                ['VIAL', 'Vial', null],
                ['TUBE', 'Tube', null],
                ['SACHET', 'Sachet', null],
                ['PCS', 'Pcs', null],
                ['STRIP', 'Strip', 'Satuan kemasan strip berisi beberapa tablet/kapsul.'],
            ],
            J::GolonganObat->value => [
                ['OB-BEBAS', 'Obat Bebas', 'Dapat diperoleh tanpa resep dokter (lingkaran hijau).'],
                ['OB-TERBATAS', 'Obat Bebas Terbatas', 'Disertai tanda peringatan khusus (lingkaran biru).'],
                ['OB-KERAS', 'Obat Keras', 'Wajib menggunakan resep dokter (lingkaran merah K).'],
                ['PSIKOTROPIKA', 'Psikotropika', 'Obat keras dengan pengawasan pelaporan psikotropika.'],
                ['NARKOTIKA', 'Narkotika', 'Wajib resep asli dan pencatatan khusus narkotika.'],
            ],
            J::KategoriProduk->value => [
                ['KAT-OBAT', 'Obat-obatan', 'Produk sediaan farmasi terapeutik.'],
                ['KAT-BMHP', 'Bahan Medis Habis Pakai (BMHP)', 'Spuit, kasa steril, infus set, dan habis pakai klinis.'],
                ['KAT-ALKES', 'Alat Kesehatan', 'Alat medis pendukung pemeriksaan dan terapi.'],
                ['KAT-VIT', 'Vitamin & Suplemen', 'Suplemen kesehatan dan multivitamin.'],
                ['KAT-TOP', 'Perawatan Kulit & Topikal', 'Produk dermatologi dan perawatan luar.'],
                ['KAT-NUT', 'Nutrisi Medis', 'Sediaan nutrisi enteral dan parenteral.'],
            ],
            J::Formularium->value => [
                ['FORM-STD', 'Formularium klinik', 'Obat standar yang dapat diresepkan sesuai kewenangan dokter.',
                    ['approvalRequired' => false, 'cakupan' => 'Kewenangan dokter umum & spesialis sesuai praktik klinik']],
                ['FORM-APPROVAL', 'Perlu persetujuan', 'Obat memerlukan persetujuan dokter penanggung jawab atau farmasi.',
                    ['approvalRequired' => true, 'cakupan' => 'Memerlukan verifikasi DPJP atau apoteker sebelum diproses']],
                ['FORM-RESTRICTED', 'Restriksi unit layanan', 'Obat hanya tersedia untuk unit atau layanan yang ditetapkan.',
                    ['approvalRequired' => true, 'cakupan' => 'Dibatasi untuk unit atau poli tertentu yang terdaftar']],
            ],
            J::ObatKhusus->value => [
                ['ANTIBIOTIC-RESERVE', 'Antibiotik restriksi', 'Penggunaan memerlukan indikasi dan evaluasi klinis.',
                    ['kategori' => 'Obat Khusus', 'approvalRequired' => true, 'doubleCheckRequired' => false]],
                ['HIGH-ALERT', 'High-alert medication', 'Memerlukan double check sebelum dispensing.',
                    ['kategori' => 'Obat Khusus', 'approvalRequired' => false, 'doubleCheckRequired' => true]],
                ['CONTROLLED', 'Obat terkendali', 'Mengikuti pencatatan dan persetujuan sesuai kebijakan fasilitas.',
                    ['kategori' => 'Obat Khusus', 'approvalRequired' => true, 'doubleCheckRequired' => true]],
            ],
        ];

        foreach ($data as $jenis => $rows) {
            foreach ($rows as $row) {
                PharmacyReference::firstOrCreate(
                    ['jenis' => $jenis, 'kode' => $row[0]],
                    ['nama' => $row[1], 'keterangan' => $row[2], 'meta' => $row[3] ?? null, 'is_active' => true],
                );
            }
        }
    }
}
