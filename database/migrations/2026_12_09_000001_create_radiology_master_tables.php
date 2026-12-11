<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master radiologi, selaras dengan SATUSEHAT:
 * - radiology_references: kategori, modalitas (kode DICOM), proyeksi, lokasi anatomi (SNOMED CT),
 *   bahan kontras (KFA), alat (AE Title DICOM). Satu tabel, dibedakan kolom `jenis`.
 * - radiology_exams: katalog pemeriksaan (LOINC untuk ServiceRequest.code).
 * Tidak ada hapus: master dirujuk order & hasil, cukup dinonaktifkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radiology_references', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 20);
            $table->string('kode', 30);
            $table->string('nama', 150);
            $table->string('keterangan', 255)->nullable();
            // Kode terminologi standar (DICOM / SNOMED CT / KFA) sesuai jenis.
            $table->string('kode_standar', 30)->nullable();
            $table->string('display_standar', 150)->nullable();
            // Alat -> modalitas.
            $table->foreignId('parent_id')->nullable()->constrained('radiology_references')->nullOnDelete();
            // Data khusus jenis: rute kontras; merk/tipe, nomor seri, AE Title alat.
            $table->json('meta')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('urutan')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['jenis', 'kode']);
            $table->index(['jenis', 'is_active', 'urutan']);
        });

        Schema::create('radiology_exams', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique();
            $table->string('nama', 150);
            $table->foreignId('kategori_id')->constrained('radiology_references');
            $table->foreignId('modalitas_id')->constrained('radiology_references');
            $table->foreignId('lokasi_anatomi_id')->nullable()->constrained('radiology_references');
            $table->json('proyeksi_ids')->nullable();
            $table->string('kontras', 10)->default('tanpa');
            $table->foreignId('bahan_kontras_id')->nullable()->constrained('radiology_references');
            $table->boolean('butuh_lateralitas')->default(false);
            $table->string('loinc_code', 10)->nullable();
            $table->string('loinc_display', 255)->nullable();
            $table->string('icd9cm_code', 10)->nullable();
            $table->text('persiapan')->nullable();
            $table->unsignedSmallInteger('durasi_menit')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('urutan')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'urutan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radiology_exams');
        Schema::dropIfExists('radiology_references');
    }
};
