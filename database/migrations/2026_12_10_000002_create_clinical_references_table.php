<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Referensi klinis sistem (hanya-baca di UI, diisi ReferensiKlinisSeeder): status kesadaran,
 * observasi vital & nyeri (LOINC + UCUM), zona anatomi (SNOMED CT), rute obat (ATC), triase (lokal).
 * Kode standar dipakai saat Observation/MedicationRequest dikirim ke SATUSEHAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinical_references', function (Blueprint $table) {
            $table->id();
            $table->string('kelompok', 30);
            $table->string('kode', 50);
            $table->string('nama', 150);
            $table->string('deskripsi', 255)->nullable();
            // Satuan tampilan & kode UCUM (Observation.valueQuantity).
            $table->string('satuan', 20)->nullable();
            $table->string('satuan_ucum', 20)->nullable();
            // Zona anatomi: sisi tampilan (Depan / Belakang ...).
            $table->string('tampilan', 100)->nullable();
            $table->string('kode_standar', 30)->nullable();
            $table->string('display_standar', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('urutan')->default(0);
            $table->timestamps();

            $table->unique(['kelompok', 'kode']);
            $table->index(['kelompok', 'is_active', 'urutan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clinical_references');
    }
};
