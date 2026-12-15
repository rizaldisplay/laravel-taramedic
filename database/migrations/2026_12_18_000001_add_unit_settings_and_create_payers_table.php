<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Organisasi > Unit & Poli:
 *  - Pengaturan unit: mode layanan (walk-in / terjadwal / keduanya) dan kuota kunjungan harian (null = tanpa batas).
 *  - Master penjamin: daftar penjamin (BPJS, asuransi rekanan, umum) yang dipetakan ke jenis tarif internal klinik.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polis', function (Blueprint $table) {
            $table->string('mode_layanan', 20)->default('hybrid')->after('untuk_antrean');
            $table->unsignedSmallInteger('kuota_harian')->nullable()->after('mode_layanan');
        });

        Schema::create('payers', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique();
            $table->string('nama', 100);
            $table->string('deskripsi', 255)->nullable();
            $table->string('jenis_tarif', 20)->index();
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $sekarang = now();
        DB::table('payers')->insertOrIgnore([
            ['kode' => 'UMUM', 'nama' => 'Umum', 'deskripsi' => 'Pasien membayar sendiri.', 'jenis_tarif' => 'umum', 'is_active' => true, 'created_at' => $sekarang, 'updated_at' => $sekarang],
            ['kode' => 'BPJS', 'nama' => 'BPJS Kesehatan', 'deskripsi' => 'Jaminan Kesehatan Nasional.', 'jenis_tarif' => 'bpjs', 'is_active' => true, 'created_at' => $sekarang, 'updated_at' => $sekarang],
            ['kode' => 'ASURANSI', 'nama' => 'Asuransi', 'deskripsi' => 'Asuransi swasta / perusahaan.', 'jenis_tarif' => 'asuransi', 'is_active' => true, 'created_at' => $sekarang, 'updated_at' => $sekarang],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payers');
        Schema::table('polis', function (Blueprint $table) {
            $table->dropColumn(['mode_layanan', 'kuota_harian']);
        });
    }
};
