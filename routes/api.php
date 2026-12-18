<?php

use App\Events\QueueDisplayUpdated;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\Display\QueueDisplayConfigController;
use App\Http\Controllers\Api\InformasiKlinik\InformasiKlinikController;
use App\Http\Controllers\Api\Pelayanan\PoliRawatJalanController;
use App\Http\Controllers\Api\Pengaturan\MetodePembayaranController;
use App\Http\Controllers\Api\PerangkatPublik\PairingPerangkatController;
use App\Http\Controllers\Api\Persetujuan\AlurPersetujuanController;
use App\Http\Controllers\Api\Persetujuan\KotakPersetujuanController;
use App\Http\Controllers\Api\Queue\CounterController;
use App\Http\Controllers\Api\Queue\KioskController;
use App\Http\Controllers\Api\Registrasi\AppointmentController;
use App\Http\Controllers\Api\Registrasi\PatientController;
use App\Http\Controllers\Api\Registrasi\ReferralController;
use App\Http\Controllers\Api\Registrasi\RegionController;
use App\Http\Controllers\Api\Registrasi\RegistrationMonitoringController;
use App\Http\Controllers\Api\Registrasi\RegistrationOptionsController;
use App\Http\Controllers\Api\Registrasi\VisitController;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// SDMK: rute berkas bertanda tangan tetap publik; sisanya dilindungi auth:api di dalam file.
require __DIR__.'/sdmk.php';

// Public Auth Routes
Route::prefix('auth')->group(function () {
    // Throttle per IP untuk menahan tebak password/OTP beruntun.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:10,1');
    Route::post('/refresh', [AuthController::class, 'refresh'])->middleware('throttle:30,1');

    // Protected Routes (Harus Login)
    Route::middleware('auth:api')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
    });

});

// Protected API Routes Berdasarkan Role
Route::middleware(['auth:api'])->group(function () {

    // Khusus Admin
    Route::middleware('role:admin,admin_sistem')->prefix('admin')->group(function () {
        Route::get('/dashboard-stats', function () {
            return response()->json(['message' => 'Akses khusus Super Admin']);
        });
        // CRUD User / Setting Klinik
    });

    // Akses Dokter & Admin
    Route::middleware('role:admin,admin_sistem,dokter')->prefix('medis')->group(function () {
        Route::get('/rekam-medis', function () {
            return response()->json(['message' => 'Akses Rekam Medis Pasien']);
        });
        // Input Diagnosa, Resep Obat, dll
    });

    // Akses Pendaftaran
    Route::middleware('role:admin,admin_sistem,perawat,pendaftaran')
        ->prefix('pendaftaran')
        ->group(function () {

            // Antrean
            // Route::get('/antrean', [QueueController::class, 'index']);

            // Registrasi kunjungan
            // Route::post('/registrasi', [RegistrationController::class, 'store']);
            // Route::get('/registrasi/{registration}', [RegistrationController::class, 'show']);

            // Cetak kartu pasien
            // Route::get('/pasien/{patient}/kartu', [PatientsController::class, 'show']);

        });

    // Device Management
    Route::prefix('devices')->group(function () {
        Route::get('/', [DeviceController::class, 'index']);
        Route::delete('/{id}', [DeviceController::class, 'revoke']);
    });

    // Audit Logs (Khusus Admin)
    Route::middleware('role:admin,admin_sistem')->get('/audit-logs', function () {
        $logs = AuditLog::with('user:id,name,username')
            ->latest()
            ->paginate(20);

        return response()->json(['status' => true, 'data' => $logs]);
    });

});

/* Konfigurasi layar TV: dibaca publik oleh layar, diubah oleh admin */
Route::get('queue-display/config', [QueueDisplayConfigController::class, 'show'])->middleware(['throttle:60,1', 'perangkat.publik:display']);
Route::get('queue-display/board', [QueueDisplayConfigController::class, 'board'])->middleware(['throttle:120,1', 'perangkat.publik:display']);
// Jadwal praktik dokter hari ini untuk panel layar TV (tanpa data pasien; layar tidak login).
Route::get('queue-display/doctor-schedule', [QueueDisplayConfigController::class, 'doctorSchedule'])->middleware(['throttle:30,1', 'perangkat.publik:display']);

// Gambar QRIS resmi: hanya URL bertanda tangan (dibuat MetodePembayaranService::gambarUrl, 30 menit), tanpa token.
Route::get('pengaturan/metode-pembayaran/qris', [MetodePembayaranController::class, 'gambar'])
    ->middleware(['signed', 'throttle:60,1'])->name('pengaturan.metode-pembayaran.qris');

// Identitas klinik + informasi aktif untuk layar antrean / kiosk (publik: perangkat tidak login; tanpa PHI).
Route::get('informasi-klinik/publik', [InformasiKlinikController::class, 'publik'])->middleware('throttle:30,1');

/* Digunakan Untuk Mendaftar Nomor Antrian Di Kiosk */
Route::prefix('antrean')->group(function () {
    Route::post('/daftar', [KioskController::class, 'store'])->middleware(['throttle:60,1', 'perangkat.publik:kiosk']);
});

/*
 * Pairing perangkat publik (Mesin Antrean / Layar Antrean): publik karena perangkat tidak punya akun staf.
 * Hanya mengembalikan nama/jenis/unit perangkat; kredensial = cookie HttpOnly. Lihat PairingPerangkatController.
 */
Route::prefix('perangkat-publik')->controller(PairingPerangkatController::class)->group(function () {
    Route::post('aktivasi', 'aktivasi')->middleware('throttle:10,1');
    Route::post('permintaan', 'permintaan')->middleware('throttle:12,1');
    Route::get('permintaan/status', 'statusPermintaan')->middleware('throttle:40,1');
    Route::get('saya', 'saya')->middleware('throttle:30,1');
});

// ---------------------------------------------------------------------------
// API data klinik: wajib login (JWT). Kiosk (antrean/daftar) tetap publik.
// ---------------------------------------------------------------------------
Route::middleware('auth:api')->group(function () {
    Route::get('queue-display/units', [QueueDisplayConfigController::class, 'units']);
    Route::put('queue-display/config', [QueueDisplayConfigController::class, 'update'])->middleware('role:admin,admin_sistem');

    require __DIR__.'/unit-poli.php';
    require __DIR__.'/master-penjamin.php';
    require __DIR__.'/informasi-klinik.php';
    require __DIR__.'/lokasi-pelayanan.php';
    require __DIR__.'/loket-counter.php';
    require __DIR__.'/divisi-jabatan.php';
    require __DIR__.'/pemasok.php';
    require __DIR__.'/permintaan-pengadaan.php';
    require __DIR__.'/pesanan-pembelian.php';
    require __DIR__.'/penerimaan-barang.php';
    require __DIR__.'/retur-pemasok.php';
    require __DIR__.'/faktur-pemasok.php';
    require __DIR__.'/pembayaran-pemasok.php';
    require __DIR__.'/umur-utang-pemasok.php';
    require __DIR__.'/gudang.php';
    require __DIR__.'/saldo-batch.php';
    require __DIR__.'/item-persediaan.php';
    require __DIR__.'/transaksi-stok.php';
    require __DIR__.'/alat-reusable.php';
    require __DIR__.'/dashboard-persediaan.php';
    require __DIR__.'/produk-obat.php';
    require __DIR__.'/tarif-obat.php';
    require __DIR__.'/master-radiologi.php';
    require __DIR__.'/master-diagnosis.php';
    require __DIR__.'/master-referensi-klinis.php';
    require __DIR__.'/master-tindakan.php';
    require __DIR__.'/master-layanan.php';
    require __DIR__.'/master-laboratorium.php';
    require __DIR__.'/master-farmasi.php';
    require __DIR__.'/pengguna.php';
    require __DIR__.'/pengaturan.php';
    require __DIR__.'/perangkat-pegawai.php';
    require __DIR__.'/perangkat-publik.php';

    /* Digunakan Untuk Mendapatkan Data Antrian dan Mengubah Status Antrian */
    Route::prefix('counter/{counter}')->group(function () {
        // Rute untuk mengambil data dashboard (API)
        Route::get('/data', [CounterController::class, 'dashboard'])->name('counter.data');

        // Rute aksi antrean
        Route::post('/call-next', [CounterController::class, 'callNext'])->name('counter.call-next');
        Route::post('/call-next-skip', [CounterController::class, 'callNextSkip'])->name('counter.call-next-skip');
        Route::post('/tickets/{ticket}/recall', [CounterController::class, 'recall'])->name('counter.recall');
        Route::patch('/tickets/{ticket}/start-serving', [CounterController::class, 'startServing'])->name('counter.start-serving');
        Route::patch('/tickets/{ticket}/defer', [CounterController::class, 'defer'])->name('counter.defer');
        Route::patch('/tickets/{ticket}/complete', [CounterController::class, 'complete'])->name('counter.complete');
    });

    // ---- Pasien ----
    Route::get('patients', [PatientController::class, 'index'])
        ->middleware('throttle:120,1');

    // Throttle ketat: endpoint ini mengungkap apakah seseorang terdaftar sebagai pasien.
    Route::get('patients/check-nik/{nik}', [PatientController::class, 'checkNik'])
        ->where('nik', '[0-9]{16}')
        ->middleware('throttle:30,1');

    Route::post('patients', [PatientController::class, 'store']);
    Route::get('patients/{patient}', [PatientController::class, 'show'])->whereNumber('patient');
    Route::get('patients/{patient}/summary', [PatientController::class, 'summary'])->whereNumber('patient');
    Route::put('patients/{patient}', [PatientController::class, 'update'])->whereNumber('patient');
    Route::get('patients/{patient}/satusehat', [PatientController::class, 'satusehat'])->whereNumber('patient');
    Route::patch('patients/{patient}/status', [PatientController::class, 'changeStatus'])->whereNumber('patient');

    // ---- Pendaftaran kunjungan ----
    Route::get('registration/options', RegistrationOptionsController::class);
    Route::get('registration/monitoring', RegistrationMonitoringController::class)->middleware('throttle:120,1');
    Route::post('visits', [VisitController::class, 'store']);

    // ---- Pelayanan klinis: Poli Rawat Jalan (FHIR Encounter) ----
    Route::prefix('poli-rawat-jalan')->group(function () {
        Route::get('options', [PoliRawatJalanController::class, 'options']);
        Route::get('/', [PoliRawatJalanController::class, 'index'])->middleware('throttle:120,1');
        Route::post('call-next', [PoliRawatJalanController::class, 'callNext'])->middleware('throttle:60,1');
        Route::post('{visit}/call', [PoliRawatJalanController::class, 'call'])->whereNumber('visit')->middleware('throttle:60,1');
        Route::patch('{visit}/status', [PoliRawatJalanController::class, 'updateStatus'])->whereNumber('visit');
    });

    // ---- Pusat Persetujuan: Kotak Persetujuan (semua peran; detail hanya yang terlibat) ----
    Route::prefix('approvals')->group(function () {
        Route::get('/', [KotakPersetujuanController::class, 'index'])->middleware('throttle:120,1');
        Route::get('{approval}', [KotakPersetujuanController::class, 'show'])->whereNumber('approval');
        Route::post('{approval}/decide', [KotakPersetujuanController::class, 'decide'])->whereNumber('approval')->middleware('throttle:60,1');
        Route::post('{approval}/cancel', [KotakPersetujuanController::class, 'cancel'])->whereNumber('approval')->middleware('throttle:30,1');
        Route::post('{approval}/resubmit', [KotakPersetujuanController::class, 'resubmit'])->whereNumber('approval')->middleware('throttle:30,1');
    });

    // ---- Pusat Persetujuan: Alur Persetujuan (admin) ----
    Route::prefix('approval-flows')->group(function () {
        Route::get('options', [AlurPersetujuanController::class, 'options']);
        Route::get('/', [AlurPersetujuanController::class, 'index']);
        Route::post('/', [AlurPersetujuanController::class, 'store'])->middleware('throttle:30,1');
        Route::put('{flow}', [AlurPersetujuanController::class, 'update'])->whereNumber('flow')->middleware('throttle:30,1');
        Route::patch('{flow}/active', [AlurPersetujuanController::class, 'toggle'])->whereNumber('flow')->middleware('throttle:30,1');
    });

    // ---- Rujukan pasien (FHIR ServiceRequest) ----
    Route::prefix('referrals')->group(function () {
        Route::get('/', [ReferralController::class, 'index'])->middleware('throttle:120,1');
        Route::get('options', [ReferralController::class, 'options']);
        Route::post('/', [ReferralController::class, 'store'])->middleware('throttle:30,1');
        Route::get('{referral}', [ReferralController::class, 'show'])->whereNumber('referral');
        Route::patch('{referral}/status', [ReferralController::class, 'updateStatus'])->whereNumber('referral');
    });

    // ---- Penjadwalan kunjungan (FHIR Appointment) ----
    Route::prefix('appointments')->group(function () {
        Route::get('/', [AppointmentController::class, 'index'])->middleware('throttle:120,1');
        Route::get('ringkasan', [AppointmentController::class, 'ringkasan']);
        Route::get('options', [AppointmentController::class, 'options']);
        Route::get('slots', [AppointmentController::class, 'slots'])->middleware('throttle:120,1');
        Route::post('/', [AppointmentController::class, 'store'])->middleware('throttle:30,1');
        Route::patch('{appointment}/cancel', [AppointmentController::class, 'cancel'])->whereNumber('appointment');
    });

    // ---- Wilayah (diteruskan dari Wilayah.id, di-cache) ----
    // Format kode dibatasi agar input tidak bisa menyusup ke URL permintaan keluar.
    Route::prefix('regions')->group(function () {
        Route::get('provinces', [RegionController::class, 'provinces']);
        Route::get('provinces/{province}/regencies', [RegionController::class, 'regencies'])
            ->where('province', '[0-9]{2}');
        Route::get('regencies/{regency}/districts', [RegionController::class, 'districts'])
            ->where('regency', '[0-9]{2}\.[0-9]{2}');
        Route::get('districts/{district}/villages', [RegionController::class, 'villages'])
            ->where('district', '[0-9]{2}\.[0-9]{2}\.[0-9]{2}');
    });
});

/* Route uji realtime: hanya aktif di environment local. */
if (app()->environment('local')) {
    Route::post('/auth/send-message', function (Request $request) {
        QueueDisplayUpdated::dispatch($request->input('message', 'Halo dari Laravel!'));

        return response()->json(['status' => 'Pesan terkirim']);
    });

    Route::post('/queue/call', function (Request $request) {
        // Simulasi data antrean disesuaikan dengan interface AnnouncementPayload TS
        $announcementData = [
            'message' => 'Nomor antrean Anda B-042, silakan menuju Ruang 3',
            'ticket_number' => 'B-050',
            'service_name' => 'Poli Gigi',
            'service_code' => 'PG',       // Opsional
            'counter_name' => 'Ruang 2',
            'counter_code' => 'R2',       // Opsional
            'call_id' => 3,        // Opsional
            'called_at' => now()->toIso8601String(), // Opsional (format ISO 8601)
        ];

        // Trigger event ke Reverb
        QueueDisplayUpdated::dispatch($announcementData);

        return response()->json([
            'status' => 'success',
            'message' => 'Layar berhasil diupdate',
        ]);
    });
}
