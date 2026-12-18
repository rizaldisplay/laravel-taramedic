# Taramedic — Backend (Laravel)

API dan aturan bisnis sistem informasi klinik Taramedic (pendaftaran rawat jalan, antrean, EMR, farmasi, pengadaan, kasir, masterdata). Frontend utamanya adalah SPA React di `../../react-taramedic/Taramedic-Vite`, yang hanya berisi UI: setiap aturan dan otorisasi **wajib** ditegakkan di sini. Data yang ditangani adalah **data kesehatan pasien (PHI)**.

Repo ini berawal dari NAVA (sistem antrean kiosk berbasis Livewire; README.md masih panduan instalasi NAVA). Halaman Livewire lama tetap ada dan berjalan berdampingan dengan API untuk React.

## Perintah

```bash
composer install
php artisan test                 # seluruh suite Pest (SQLite in-memory, lihat phpunit.xml)
php artisan test --filter=Nama   # satu file/test
vendor/bin/pint --dirty          # format file yang berubah
composer dev                     # serve + reverb + queue:listen + vite sekaligus
```

Sebelum menyatakan selesai: `php artisan test` (seluruh suite) dan `vendor/bin/pint --dirty`.

## Stack

PHP 8.3, Laravel 13, JWT (`php-open-source-saver/jwt-auth`, guard `api`), Laravel Reverb (WebSocket), Livewire 4, Pest 4. Database: MySQL saat development lokal (`.env.example`), PostgreSQL 17 + pgvector di Docker produksi (`../../docker-compose.yml`), SQLite in-memory untuk test. Jangan menulis SQL yang hanya jalan di satu engine.

## Arsitektur

```
routes/api.php                 auth, rute publik (kiosk, layar TV, pairing), lalu grup auth:api yang me-require file per modul
routes/<modul>.php             satu file per modul (master-layanan.php, sdmk.php, pemasok.php, ...)
routes/web.php                 halaman Livewire lama: /kiosk, /display, /operator, /admin/*
routes/channels.php            channel privat broadcasting
routes/console.php             jadwal: queue:auto-no-show (tiap menit), appointments:mark-noshow (00:10)
app/Http/Controllers/Api/      controller tipis, dikelompokkan per domain (Masterdata/<Modul>, Pengadaan, Registrasi, Queue, ...)
app/Http/Requests/<Modul>/     validasi + helper (filters(), pageNumber(), perPage(), toAttributes())
app/Http/Resources/<Modul>/    bentuk respons JSON (kontrak dengan frontend)
app/Services/<Modul>/          logika bisnis per modul
app/Actions/<Domain>/          satu aksi per kelas (Approval, Queue, Registrasi, Masterdata/...)
app/DTOs/                      objek data antarlapisan
app/Enums/                     enum ber-label; nilai & label dipakai frontend apa adanya
app/Policies/                  otorisasi per model, didaftarkan di AppServiceProvider (Gate::policy)
app/Events + app/Listeners     broadcast realtime dan jejak audit (Log*Change, RecordSdmkActivity, Sinkron*)
app/Http/Middleware/           CheckRole, EnsureAccountActive, EnsureSessionActive, IdentifikasiPerangkatPublik
resources/views/components/    komponen Livewire (admin, auth, display, kiosk, operator)
database/seeders/              data master awal (AdminSeeder, ReferensiKlinisSeeder, ...)
tests/Feature/                 satu file test per modul API (<Modul>ApiTest.php)
```

Pola modul baru (ikuti modul yang sudah ada, mis. Master Layanan):
- Rute di file `routes/<modul>.php`, lalu `require` di dalam grup `auth:api` di `routes/api.php`. Beri `->whereNumber()` pada parameter id dan `throttle` pada daftar, impor, dan ekspor.
- Controller tipis: validasi lewat FormRequest, logika di Service/Action, otorisasi lewat Policy (`Gate::authorize`) atau gate di `AppServiceProvider`.
- Tanpa DELETE untuk data yang sudah dirujuk transaksi: pakai nonaktif (`PATCH .../status`) dan catat riwayat.
- Setiap perubahan dicatat (tabel riwayat modul atau `AuditLogService::record`).

## Kontrak dengan frontend

- Bentuk respons: `{ message?, data, meta? }`. Paginasi: `meta: { currentPage, perPage, totalData, lastPage }`. Sebagian rute lama juga mengirim `status: true|false`.
- Error: `message` berbahasa Indonesia yang aman ditampilkan; 422 untuk validasi, 403 untuk akses. Jangan membocorkan stack atau SQL (`APP_DEBUG=false` di produksi).
- Perubahan kontrak API (nama field, label enum, status code): cek pemakaiannya di `../../react-taramedic/Taramedic-Vite/src` (service di `src/services/*Api.ts` dan `src/features/**/services`, tipe di `src/types`) dan ubah kedua sisi bersamaan.
- Peran (`app/Enums/UserRole.php`, sama dengan `src/types/role.ts` di frontend): `admin` (Superadmin), `dokter`, `admin_sistem`, `pendaftaran`, `farmasi`, `pengadaan`, `perawat`, `kasir`. `UserRole::pengelola()` = peran pengelola data master.

## Auth & sesi

- Login: `POST /auth/login` → OTP WhatsApp (job `SendWhatsAppOtp`, Fonnte) → `POST /auth/verify-otp` → `data.authorization.{access_token, refresh_token}`. Refresh lewat `POST /auth/refresh` (refresh token di tabel `refresh_tokens`). Semua di `AuthController`.
- Frontend mengirim `X-Device-Id` di setiap request. `EnsureSessionActive` dan `EnsureAccountActive` (ditempel ke semua rute API di `bootstrap/app.php`) menolak token dari akun nonaktif atau sesi perangkat yang diakhiri (401 `sesi_berakhir`). Jangan dilepas.
- Perangkat publik (Mesin Antrean / Layar Antrean) tidak login: dikenali middleware `perangkat.publik:kiosk|display` lewat cookie HttpOnly atau header `X-Perangkat-Token`. Pairing di `PairingPerangkatController`. `PUBLIC_DEVICE_ENFORCE` mengatur apakah pairing wajib.

## Domain penting

- **Antrean**: kiosk `POST /antrean/daftar` (`KioskController`, publik). Loket memanggil lewat `/counter/{counter}/...` (`CounterController`, `QueueManager`): call-next, recall, start-serving, defer, complete. Status tiket di `QueueTicketStatus`.
- **Realtime (Reverb)**: channel publik `queue-board` (`.queue.updated`, sinyal muat ulang), `display-board` (`.display.updated`, payload pengumuman: nomor tiket, layanan, loket, `call_id`), `counter.{id}` (`.counter.updated`). Payload channel publik tidak boleh memuat data pasien.
- **Layar TV**: `queue-display/config|board|doctor-schedule` (publik untuk perangkat display); konfigurasi diubah admin lewat `PUT queue-display/config`.
- **Pusat Persetujuan**: `app/Actions/Approval/*` (Submit, Decide, Cancel, Resubmit, ApprovalRouting) dan alur di `ApprovalFlow`. Modul sumber menyinkronkan status dokumennya lewat listener event `ApprovalRequestDecided|Cancelled|Resubmitted`: saat ini Permintaan Pengadaan (`SinkronPermintaanPengadaan`) Pesanan Pembelian (`SinkronPesananPembelian`), Retur Pemasok (`SinkronReturPemasok`), Pembayaran Pemasok (`SinkronPembayaranPemasok`), dan Transaksi Stok (`SinkronTransaksiStok`, jenis `penyesuaian_stok` & `pemusnahan_obat`). Event keputusan dikirim SETELAH transaksi persetujuan selesai: listener tidak bisa menggagalkan keputusan, jadi validasi berat dilakukan saat pengajuan.
- **Penerimaan Barang**: `routes/penerimaan-barang.php`, `PenerimaanBarangController`, `PenerimaanBarangService`, model `GoodsReceipt`/`GoodsReceiptItem`. Alur draft → diposting | dibatalkan (alasan wajib); tanpa DELETE, dokumen diposting tidak bisa diubah. Dengan PO hanya untuk PO `disetujui`/`diterima_sebagian`; total per item PO ≤ sisa, dicek ulang di dalam kunci baris saat posting. Posting menulis `stock_ledger` (buku besar persediaan, hanya-tambah, saldo = SUM(jumlah) per gudang/produk/satuan/batch), menaikkan `purchase_order_items.jumlah_diterima`, mengubah status PO, dan menambah log PO `diterima`.
- **Retur Pemasok**: `routes/retur-pemasok.php`, `ReturPemasokController`, `ReturPemasokService`, model `SupplierReturn`/`SupplierReturnItem`/`SupplierReturnLog`. Retur dari satu GR diposting; batas per batch = min(diterima − retur lain menunggu/disetujui, stok tersedia). Saat diajukan jumlahnya DICADANGKAN; saat disetujui (listener) stok dikurangi lewat `stock_ledger` negatif (jenis `retur_pemasok`). PO tidak diubah.
- **Faktur Pemasok**: `routes/faktur-pemasok.php`, `FakturPemasokController`, `FakturPemasokService`, model `SupplierInvoice`/`SupplierInvoiceItem`/`SupplierInvoicePayment`/`SupplierInvoiceLog`. Faktur dari satu GR diposting; alur draft → posting → `belum_dibayar` → `dibayar_sebagian`/`lunas`; draft dihapus, faktur diposting tanpa pembayaran (dan tanpa pembayaran yang sedang diajukan) dibatalkan dengan alasan. Batas tagih per baris GR = diterima − retur (menunggu/disetujui) − faktur diposting lain; draft tidak memakai jatah, dicek ulang di dalam kunci GR saat posting. Nomor faktur pemasok unik per pemasok (kecuali yang dibatalkan). Nominal dihitung dalam sen. Tidak mengubah stok/PO. Tidak ada endpoint bayar langsung: `supplier_invoice_payments` hanya diisi `terapkanPembayaran()` dari modul Pembayaran.
- **Pembayaran Pemasok**: `routes/pembayaran-pemasok.php`, `PembayaranPemasokController`, `PembayaranPemasokService`, model `SupplierPayment`/`SupplierPaymentAllocation`/`SupplierPaymentLog`. Satu pembayaran = satu pemasok, dialokasikan ke beberapa faktur terbuka. Alur draft → ajukan → `menunggu_persetujuan` → (Pusat Persetujuan, `pembayaran_pemasok`, hanya Setuju/Tolak) → `dialokasikan` | `ditolak`; tarik → draft; draft → `dibatalkan` (tanpa DELETE). Batas per faktur = sisa − alokasi pembayaran lain yang menunggu; saat diajukan nominal DICADANGKAN (dicek dalam kunci faktur). Saat disetujui listener menerapkan tiap alokasi ke faktur (baris `supplier_invoice_payments` + `dibayar`/status faktur). Hanya mencatat keputusan, tanpa transfer bank.
- **Umur Utang Pemasok**: `GET /umur-utang-pemasok` (`UmurUtangPemasokController`, `UmurUtangPemasokService`), laporan hanya-baca atas faktur `belum_dibayar`/`dibayar_sebagian` yang masih bersisa, posisi per hari ini. Rentang (`RENTANG`): `belum_jatuh_tempo` (jatuh tempo ≥ hari ini), `1_30_hari`, `31_60_hari`, `61_90_hari`, `lebih_90_hari`, diterjemahkan ke batas tanggal `jatuh_tempo`. Ringkasan mengikuti pencarian, tidak mengikuti filter rentang. Hak lihat = `viewAny` faktur.
- **Gudang**: `routes/gudang.php`, `GudangController`, `GudangService`, model `Warehouse`, enum `TipeGudang`. Dokumen pengadaan dan `stock_ledger` tetap menyimpan NAMA gudang di kolom string (`Warehouse::KOLOM_GUDANG`, tabel => kolom; `stock_documents` punya `gudang` + `gudang_tujuan`); master ini sumber pilihan yang sah. Form Permintaan/PO/Penerimaan hanya menerima gudang aktif (rule `GudangAktif`, tanpa peka huruf; nilai lama tetap diterima saat mengubah dokumen) dan menyimpan ejaan resmi (`Warehouse::namaKanonik`); `opsi.gudang` = `Warehouse::namaAktif()`. Ganti nama gudang ikut memperbarui semua kolom itu dalam satu transaksi. Arsip ditolak bila masih ada saldo stok atau GR draft; hapus permanen hanya bila nama belum pernah dipakai. Kode & nama unik tanpa peka huruf. Modul stok baru yang menulis `gudang` wajib memvalidasi dengan `GudangAktif` dan menambahkan tabel/kolomnya ke `KOLOM_GUDANG`.
- **Saldo & Batch**: `routes/saldo-batch.php`, `SaldoBatchController`, `SaldoBatchService`, model `StockLot`/`StockReservation`, enum `KelayakanLot`/`StatusReservasi`. Saldo lot = agregat `stock_ledger` per gudang/produk/satuan/batch (urut FEFO, lot bersaldo nol disembunyikan kecuali `saldoNol=1`); nilai unit = harga masuk terakhir lot itu (GR diposting atau saldo awal), tanpa memandang gudang. `stock_lots` hanya menyimpan blokir (alasan wajib) dan menjadi baris kunci saat reservasi; `stock_reservations` aktif → dilepas (alasan wajib, tanpa DELETE). Kelayakan: diblokir > kedaluwarsa > layak; reservasi hanya untuk lot layak dan ≤ tersedia (dicek dalam kunci lot). Aksi lot dikirim dengan kunci `gudang, produkId, satuan, nomorBatch`.
- **Obat / Alkes & BMHP (Persediaan)**: `GET /item-persediaan?jenis=obat|alkes_bmhp` (`ItemPersediaanController`, `ItemPersediaanService`). Item persediaan = produk Master Produk (`drug_products`) dipilah menurut `kelas` (Obat; Alkes + BMHP), tidak ada tabel item terpisah. Saldo agregat semua gudang dikonversi ke satuan dasar (jumlah × `isi` kemasan; satuan tanpa kemasan ditandai `satuanTakDikenal`, tidak dijumlahkan). Satu-satunya isian milik persediaan: `drug_products.stok_minimum` (satuan dasar, `PATCH /item-persediaan/{produk}/stok-minimum`, hak `manage` StockLot). Arsip/aktifkan tetap lewat status Master Produk (`bisaArsipkan` = `manage` PharmacyReference); tidak ada hapus.
- **Transaksi Stok & Persetujuan Opname**: `routes/transaksi-stok.php`, `TransaksiStokController`, `TransaksiStokService`, model `StockDocument`/`StockDocumentItem`/`StockDocumentLog`, enum `JenisTransaksiStok`/`StatusDokumenStok`/`AksiDokumenStok`. Satu dokumen = satu jenis di satu gudang untuk satu area (`obat` | `alkes_bmhp`, kelas produk seperti Item Persediaan). Saldo awal (produk aktif + batch baru, ED wajib, harga opsional; lot yang sudah ada di gudang ditolak), pengeluaran, transfer (gudang tujuan aktif & berbeda) → `POST {id}/proses` langsung menulis `stock_ledger` (jenis `saldo_awal`, `pengeluaran`, `transfer_keluar`/`transfer_masuk`). Opname & koreksi (`penyesuaian_stok`) dan pemusnahan (`pemusnahan_obat`, final) → `proses` = ajukan ke Pusat Persetujuan; saat disetujui listener menulis ledger (`opname` = selisih fisik − stok sistem yang di-snapshot saat diajukan; `koreksi` bertanda; `pemusnahan` negatif). Pengurangan selalu ≤ `tersedia()` dan dicek ulang di dalam kunci `stock_lots` saat proses; pengeluaran/transfer menolak lot diblokir/kedaluwarsa, pemusnahan/koreksi boleh. `POST /` dengan `proses: true` atomik (gagal = tidak ada draft). Draft dihapus (DELETE); menunggu → tarik → draft; dikembalikan → draft lalu ajukan ulang. Endpoint bantu: `opsi` (gudang aktif, jenis + `alurAktif`), `lot` (lot bersaldo per gudang/area, `bisaDikurangi`), `produk` (saldo awal), `mutasi` (ledger + nomor dokumen sumber GR/retur/dokumen stok). Persetujuan Opname di frontend = daftar `?status=menunggu_persetujuan&persetujuan=1` (respons juga membawa `ringkasanPersetujuan`: jumlah menunggu per jenis [ikut area & cari] dan per area [ikut cari]; `null` tanpa `persetujuan=1`); keputusan lewat `/approvals/{id}/decide`.
- **Alat Reusable**: `routes/alat-reusable.php`, `AlatReusableController`, `AlatReusableService`, model `MedicalAsset`/`MedicalAssetEvent`, enum `StatusAlat`/`JenisEventAlat`. Register alat medis dipakai ulang, terpisah dari stok (tidak menyentuh `stock_ledger`). Kode aset otomatis `AST-0001` bila kosong; kode & nomor seri unik tanpa peka huruf. Lokasi (teks bebas; saran = ruang/area aktif Lokasi Pelayanan + lokasi yang sudah dipakai) dan status HANYA berubah lewat `POST {id}/event` (sterilisasi, kalibrasi, mutasi_lokasi wajib pindah lokasi, pemeliharaan, perubahan_status wajib ganti status; jadwal kalibrasi baru hanya lewat event kalibrasi, harus > hari ini). `PUT` mengubah identitas saja dan mencatat event `ubah_data` bila ada yang berubah; registrasi mencatat event `registrasi`. Tanpa DELETE (status rusak/nonaktif). Hak: lihat & catat event = pengelola + Farmasi + Pengadaan + Perawat; daftar & ubah = pengelola + Farmasi + Pengadaan. Ringkasan: per status, `kalibrasiJatuhTempo` (≤ 30 hari, bukan rusak), `kalibrasiLewat`.
- **Dashboard Persediaan**: `GET /dashboard-persediaan` (`DashboardPersediaanController`, `DashboardPersediaanService`), hanya-baca, tanpa tabel sendiri; hak = `viewAny` StockLot. Isi: ringkasan (produk aktif, produk bersaldo, nilai stok = fisik × harga masuk terakhir lot lewat `SaldoBatchService::hargaTerakhir`, lot tanpa harga dihitung terpisah), stok menipis (`ItemPersediaanService::lengkapi`, satuan dasar), lot kedaluwarsa / ≤ 90 hari / diblokir, jumlah dokumen stok menunggu persetujuan, ringkasan kalibrasi alat reusable, 8 mutasi terbaru (`TransaksiStokService::mutasi`) + `saldoAkhir` lot sesudah mutasi.
- **Stok**: `App\Services\Persediaan\StokService` (saldo, dicadangkan = retur menunggu + reservasi aktif + pengurangan dokumen stok menunggu persetujuan (`dicadangkanDokumen`), tersedia). Modul baru yang mengeluarkan stok wajib memakai `tersedia()` agar cadangan dihormati, dan untuk pemakaian/pengeluaran biasa juga menolak lot diblokir/kedaluwarsa (retur ke pemasok boleh mengambil lot diblokir).
- **Pasien & kunjungan**: `PatientController`, `VisitController`, `PoliRawatJalanController` (FHIR Encounter), `ReferralController` (FHIR ServiceRequest), `AppointmentController` (FHIR Appointment). Banyak resource menyertakan pratinjau SATUSEHAT/FHIR.
- **Wilayah**: diteruskan dari Wilayah.id dan di-cache (`RegionService`); format kode dibatasi regex di rute.

## Keamanan (wajib)

- Backend adalah satu-satunya batas keamanan. Setiap endpoint baru: `auth:api` + Policy/gate, kecuali memang publik (kiosk/layar) dan tidak mengembalikan PHI.
- Rute publik: tanpa nama pasien, NIK, No. RM, atau nomor HP; selalu dengan `throttle`.
- Akses data sensitif (NIK lengkap, ekspor CSV berisi NIK) dicatat ke audit log.
- File privat (QRIS, berkas SDMK) hanya lewat URL bertanda tangan (`signed`) yang kedaluwarsa.
- `CORS_ALLOWED_ORIGINS` wajib diisi domain frontend di produksi (jangan `*`).
- Jangan mengirim permintaan keluar dengan input pengguna mentah di URL.
