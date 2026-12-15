<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informasi untuk pasien di layar antrean (Manajemen Klinik > Informasi Klinik):
 * teks berjalan, jam operasional, dan reservasi layanan. Tanpa data pasien.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinic_display_infos', function (Blueprint $table) {
            $table->id();
            $table->string('kategori', 30)->index();
            $table->string('judul', 120);
            $table->string('deskripsi', 300);
            $table->string('kontak_atau_jam', 60)->nullable();
            $table->string('tautan_reservasi', 255)->nullable();
            $table->unsignedSmallInteger('urutan')->default(1);
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinic_display_infos');
    }
};
