<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master layanan operasional (pendaftaran, kunjungan, billing). Berbeda dengan tabel `services`
 * yang merupakan layanan antrean kiosk. Tarif internal klinik (umum/bpjs/asuransi) bermasa berlaku.
 * Tidak ada hapus: layanan dirujuk tagihan, cukup nonaktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_services', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 40)->unique();
            $table->string('nama', 150);
            $table->text('deskripsi')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'kode']);
        });

        Schema::create('clinic_service_tariffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_service_id')->constrained('clinic_services');
            $table->string('penjamin', 10);
            $table->decimal('nominal', 14, 2);
            $table->date('berlaku_mulai');
            $table->date('berlaku_sampai')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['clinic_service_id', 'penjamin', 'berlaku_sampai'], 'cst_service_penjamin_idx');
        });

        Schema::create('clinic_service_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_service_id')->constrained('clinic_services');
            $table->string('aktivitas', 500);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['clinic_service_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_service_histories');
        Schema::dropIfExists('clinic_service_tariffs');
        Schema::dropIfExists('clinic_services');
    }
};
