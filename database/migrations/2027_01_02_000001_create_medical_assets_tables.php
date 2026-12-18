<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persediaan > Alat Reusable: register alat medis yang dipakai ulang (bukan lot stok).
 * - medical_assets: satu baris per unit alat; status & lokasi hanya berubah lewat event (riwayat utuh).
 * - medical_asset_events: riwayat lifecycle (registrasi, sterilisasi, kalibrasi, mutasi lokasi, pemeliharaan,
 *   perubahan status, ubah data), hanya-tambah. Tidak ada hapus alat: status rusak/nonaktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('medical_assets', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique();                     // AST-0001 (otomatis bila kosong)
            $table->string('nama', 150);
            $table->string('nomor_seri', 100)->nullable();            // unik tanpa peka huruf (dicek di service)
            $table->string('merk_model', 150)->nullable();
            $table->string('lokasi', 120);
            $table->date('kalibrasi_berikutnya')->nullable();
            $table->string('status', 20)->default('tersedia')->index(); // StatusAlat
            $table->text('catatan')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('kalibrasi_berikutnya');
        });

        Schema::create('medical_asset_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('medical_asset_id')->constrained('medical_assets')->cascadeOnDelete();
            $table->string('jenis', 30);                              // JenisEventAlat
            $table->string('keterangan', 500)->nullable();
            $table->string('lokasi_sebelum', 120)->nullable();
            $table->string('lokasi', 120);
            $table->string('status_sebelum', 20)->nullable();
            $table->string('status', 20);
            $table->date('kalibrasi_berikutnya')->nullable();         // jadwal baru yang ditetapkan event ini
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['medical_asset_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medical_asset_events');
        Schema::dropIfExists('medical_assets');
    }
};
