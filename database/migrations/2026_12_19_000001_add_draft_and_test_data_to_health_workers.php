<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data SDMK (Manajemen Klinik):
 *  - Pendaftaran ringkas (draf): identitas pribadi selain NIK, nama, jenis kelamin boleh dilengkapi kemudian.
 *    Kolom-kolom berikut menjadi nullable; kelengkapan dihitung di HealthWorker::identitasLengkap().
 *  - Penanda data uji (`is_test_data`) untuk membersihkan data contoh/percobaan.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const KOLOM_DRAF = [
        'tanggal_lahir', 'nomor_hp', 'alamat_lengkap',
        'province_code', 'regency_code', 'district_code', 'village_code',
        'province_name', 'regency_name', 'district_name', 'village_name',
        'nama_kontak_darurat', 'hubungan_kontak_darurat', 'nomor_hp_kontak_darurat',
    ];

    public function up(): void
    {
        Schema::table('health_workers', function (Blueprint $table) {
            $table->date('tanggal_lahir')->nullable()->change();
            $table->string('nomor_hp', 15)->nullable()->change();
            $table->text('alamat_lengkap')->nullable()->change();
            $table->string('province_code', 2)->nullable()->change();
            $table->string('regency_code', 5)->nullable()->change();
            $table->string('district_code', 8)->nullable()->change();
            $table->string('village_code', 13)->nullable()->change();
            $table->string('province_name')->nullable()->change();
            $table->string('regency_name')->nullable()->change();
            $table->string('district_name')->nullable()->change();
            $table->string('village_name')->nullable()->change();
            $table->string('nama_kontak_darurat')->nullable()->change();
            $table->string('hubungan_kontak_darurat', 50)->nullable()->change();
            $table->string('nomor_hp_kontak_darurat', 15)->nullable()->change();

            $table->boolean('is_test_data')->default(false)->index()->after('status');
        });
    }

    public function down(): void
    {
        // Kolom tidak bisa dikembalikan NOT NULL selama masih ada SDMK draf; data tidak dihapus otomatis.
        $draf = DB::table('health_workers')->where(function ($q) {
            foreach (self::KOLOM_DRAF as $k) {
                $q->orWhereNull($k);
            }
        })->count();
        if ($draf > 0) {
            throw new RuntimeException("Rollback dibatalkan: masih ada {$draf} SDMK dengan identitas belum lengkap. Lengkapi datanya terlebih dahulu.");
        }

        Schema::table('health_workers', function (Blueprint $table) {
            $table->dropIndex(['is_test_data']);
            $table->dropColumn('is_test_data');

            $table->date('tanggal_lahir')->nullable(false)->change();
            $table->string('nomor_hp', 15)->nullable(false)->change();
            $table->text('alamat_lengkap')->nullable(false)->change();
            $table->string('province_code', 2)->nullable(false)->change();
            $table->string('regency_code', 5)->nullable(false)->change();
            $table->string('district_code', 8)->nullable(false)->change();
            $table->string('village_code', 13)->nullable(false)->change();
            $table->string('province_name')->nullable(false)->change();
            $table->string('regency_name')->nullable(false)->change();
            $table->string('district_name')->nullable(false)->change();
            $table->string('village_name')->nullable(false)->change();
            $table->string('nama_kontak_darurat')->nullable(false)->change();
            $table->string('hubungan_kontak_darurat', 50)->nullable(false)->change();
            $table->string('nomor_hp_kontak_darurat', 15)->nullable(false)->change();
        });
    }
};
