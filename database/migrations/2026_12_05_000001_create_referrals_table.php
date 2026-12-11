<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rujukan pasien (masuk & keluar). Struktur mengikuti FHIR R4 `ServiceRequest` kategori
 * "Patient referral" yang dipakai SATUSEHAT: requester = dokter perujuk, performer = faskes tujuan
 * (Organization), reasonCode = diagnosis ICD-10, priority = routine|urgent|asap|stat.
 * Rujukan balik ditautkan lewat rujukan_asal_id (FHIR basedOn).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                     // ServiceRequest.identifier
            $table->string('arah', 10)->index();                       // masuk | keluar
            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('visit_id')->nullable()->constrained('visits')->nullOnDelete(); // keluar: kunjungan asal; masuk: kunjungan penerimaan
            $table->foreignId('poli_id')->nullable()->constrained('polis')->nullOnDelete();   // keluar: poli asal; masuk: unit penerima
            $table->foreignId('doctor_id')->nullable()->constrained('doctors')->nullOnDelete(); // keluar: dokter perujuk (requester)

            $table->string('faskes_nama', 150);                        // keluar: tujuan (performer); masuk: pengirim
            $table->string('faskes_kode', 20)->nullable();             // kode faskes Kemenkes/BPJS
            $table->string('faskes_ihs', 64)->nullable();              // Organization.id SATUSEHAT
            $table->string('dokter_eksternal', 150)->nullable();       // masuk: dokter pengirim; keluar: dokter/spesialis tujuan
            $table->string('layanan_tujuan', 150)->nullable();         // poli/spesialis tujuan
            $table->string('nomor_surat_asal', 60)->nullable();        // masuk: nomor surat dari faskes pengirim

            $table->date('tanggal_rujukan');                            // authoredOn
            $table->date('tanggal_diterima')->nullable();               // masuk
            $table->date('tanggal_rencana')->nullable();                // occurrenceDateTime
            $table->string('prioritas', 10)->default('routine');

            $table->string('diagnosis_kode', 10)->nullable();           // ICD-10
            $table->string('diagnosis_nama', 255)->nullable();
            $table->text('alasan');                                     // ringkasan klinis / alasan rujukan
            $table->string('catatan', 500)->nullable();                 // catatan administratif

            $table->string('status', 20)->default('menunggu')->index(); // menunggu|diterima|selesai|ditolak|dibatalkan
            $table->string('alasan_status', 255)->nullable();
            $table->foreignId('rujukan_asal_id')->nullable()->constrained('referrals')->nullOnDelete();
            $table->string('satusehat_id', 64)->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['arah', 'status', 'tanggal_rujukan']);
            $table->index(['patient_id', 'arah', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
    }
};
