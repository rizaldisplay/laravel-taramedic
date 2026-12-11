<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master diagnosis ICD-10 (WHO 2010, sama dengan yang dipakai SATUSEHAT & e-Klaim).
 * Kode dikirim ke SATUSEHAT sebagai Condition.code dengan system http://hl7.org/fhir/sid/icd-10.
 * Tidak ada hapus: kode dirujuk rekam medis/rujukan, cukup dinonaktifkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('icd10_codes', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 12);
            $table->string('terminologi', 20)->default('ICD-10-WHO');
            $table->string('versi', 20)->default('ICD10_2010');
            // Display resmi (bahasa Inggris WHO) = Coding.display di SATUSEHAT.
            $table->string('nama', 255);
            $table->text('definisi')->nullable();
            $table->string('sumber', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('mapping_status', 20)->default('belum_dipetakan');
            $table->timestamp('mapping_divalidasi_at')->nullable();
            $table->foreignId('mapping_divalidasi_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['terminologi', 'versi', 'kode']);
            $table->index('kode');
            $table->index(['is_active', 'kode']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('icd10_codes');
    }
};
