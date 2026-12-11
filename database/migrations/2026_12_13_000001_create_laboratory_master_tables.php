<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master laboratorium: kategori, spesimen (SNOMED CT untuk SATUSEHAT Specimen.type),
 * item pemeriksaan (LOINC untuk ServiceRequest/Observation.code, satuan UCUM),
 * rentang rujukan (Observation.referenceRange), dan paket pemeriksaan.
 * Tidak ada hapus untuk master yang dirujuk order: cukup nonaktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_categories', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique();
            $table->string('nama', 100);
            $table->text('deskripsi')->nullable();
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('lab_specimens', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique();
            $table->string('nama', 100);
            $table->string('tabung_wadah', 150)->nullable();
            $table->string('volume_minimal', 50)->nullable();
            $table->string('snomed_code', 20)->nullable();
            $table->string('snomed_display', 150)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('lab_tests', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 40)->unique();
            $table->string('nama', 200);
            $table->text('deskripsi')->nullable();
            $table->foreignId('lab_category_id')->constrained('lab_categories');
            $table->foreignId('lab_specimen_id')->constrained('lab_specimens');
            $table->string('jenis_hasil', 20);
            $table->string('metode', 150)->nullable();
            $table->unsignedSmallInteger('waktu_menit')->default(60);
            $table->boolean('tampil_permintaan')->default(true);
            $table->string('satuan', 30)->nullable();
            $table->string('loinc_code', 10)->nullable();
            $table->string('loinc_display', 255)->nullable();
            $table->string('loinc_status', 20)->default('perlu_ditinjau');
            $table->timestamp('loinc_divalidasi_at')->nullable();
            $table->foreignId('loinc_divalidasi_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['is_active', 'kode']);
            $table->index(['lab_category_id', 'is_active']);
            $table->index('loinc_status');
        });

        Schema::create('lab_reference_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_test_id')->constrained('lab_tests')->cascadeOnDelete();
            $table->string('kelompok', 100);
            $table->string('nilai_normal', 255);
            $table->decimal('batas_bawah', 14, 4)->nullable();
            $table->decimal('batas_atas', 14, 4)->nullable();
            $table->string('satuan', 30)->nullable();
            $table->string('nilai_kritis', 100)->nullable();
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->timestamps();
        });

        Schema::create('lab_packages', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 40)->unique();
            $table->string('nama', 200);
            $table->text('deskripsi')->nullable();
            $table->unsignedSmallInteger('estimasi_menit')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('lab_package_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lab_package_id')->constrained('lab_packages')->cascadeOnDelete();
            $table->foreignId('lab_test_id')->constrained('lab_tests');
            $table->unsignedSmallInteger('urutan')->default(0);

            $table->unique(['lab_package_id', 'lab_test_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_package_items');
        Schema::dropIfExists('lab_packages');
        Schema::dropIfExists('lab_reference_ranges');
        Schema::dropIfExists('lab_tests');
        Schema::dropIfExists('lab_specimens');
        Schema::dropIfExists('lab_categories');
    }
};
