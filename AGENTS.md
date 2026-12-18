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
- **Pusat Persetujuan**: `app/Actions/Approval/*` (Submit, Decide, Cancel, Resubmit, ApprovalRouting) dan alur di `ApprovalFlow`. Modul sumber menyinkronkan status dokumennya lewat listener event `ApprovalRequestDecided|Cancelled|Resubmitted`: saat ini Permintaan Pengadaan (`SinkronPermintaanPengadaan`) Pesanan Pembelian (`SinkronPesananPembelian`), dan Retur Pemasok (`SinkronReturPemasok`). Event keputusan dikirim SETELAH transaksi persetujuan selesai: listener tidak bisa menggagalkan keputusan, jadi validasi berat dilakukan saat pengajuan.
- **Penerimaan Barang**: `routes/penerimaan-barang.php`, `PenerimaanBarangController`, `PenerimaanBarangService`, model `GoodsReceipt`/`GoodsReceiptItem`. Alur draft → diposting | dibatalkan (alasan wajib); tanpa DELETE, dokumen diposting tidak bisa diubah. Dengan PO hanya untuk PO `disetujui`/`diterima_sebagian`; total per item PO ≤ sisa, dicek ulang di dalam kunci baris saat posting. Posting menulis `stock_ledger` (buku besar persediaan, hanya-tambah, saldo = SUM(jumlah) per gudang/produk/satuan/batch), menaikkan `purchase_order_items.jumlah_diterima`, mengubah status PO, dan menambah log PO `diterima`.
- **Retur Pemasok**: `routes/retur-pemasok.php`, `ReturPemasokController`, `ReturPemasokService`, model `SupplierReturn`/`SupplierReturnItem`/`SupplierReturnLog`. Retur dari satu GR diposting; batas per batch = min(diterima − retur lain menunggu/disetujui, stok tersedia). Saat diajukan jumlahnya DICADANGKAN; saat disetujui (listener) stok dikurangi lewat `stock_ledger` negatif (jenis `retur_pemasok`). PO tidak diubah.
- **Stok**: `App\Services\Persediaan\StokService` (saldo, dicadangkan, tersedia). Modul baru yang mengeluarkan stok wajib memakai `tersedia()` agar cadangan retur dihormati.
- **Pasien & kunjungan**: `PatientController`, `VisitController`, `PoliRawatJalanController` (FHIR Encounter), `ReferralController` (FHIR ServiceRequest), `AppointmentController` (FHIR Appointment). Banyak resource menyertakan pratinjau SATUSEHAT/FHIR.
- **Wilayah**: diteruskan dari Wilayah.id dan di-cache (`RegionService`); format kode dibatasi regex di rute.

## Keamanan (wajib)

- Backend adalah satu-satunya batas keamanan. Setiap endpoint baru: `auth:api` + Policy/gate, kecuali memang publik (kiosk/layar) dan tidak mengembalikan PHI.
- Rute publik: tanpa nama pasien, NIK, No. RM, atau nomor HP; selalu dengan `throttle`.
- Akses data sensitif (NIK lengkap, ekspor CSV berisi NIK) dicatat ke audit log.
- File privat (QRIS, berkas SDMK) hanya lewat URL bertanda tangan (`signed`) yang kedaluwarsa.
- `CORS_ALLOWED_ORIGINS` wajib diisi domain frontend di produksi (jangan `*`).
- Jangan mengirim permintaan keluar dengan input pengguna mentah di URL.
