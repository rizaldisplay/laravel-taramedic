<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jadwal kunjungan (janji temu) pasien. Struktur mengikuti resource FHIR R4 `Appointment`
 * yang dipakai SATUSEHAT: status & appointment_type memakai kode FHIR, start/end = tanggal + jam,
 * participant = pasien (IHS) + praktisi (IHS dokter via SDMK) + lokasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique(); // Appointment.identifier

            $table->foreignId('patient_id')->constrained('patients');
            $table->foreignId('poli_id')->constrained('polis');
            $table->foreignId('doctor_id')->constrained('doctors');
            $table->foreignId('service_location_id')->nullable()->constrained('service_locations')->nullOnDelete();

            $table->string('appointment_type', 20);              // v2-0276: ROUTINE | FOLLOWUP | CHECKUP
            $table->string('status', 20)->default('booked')->index(); // booked | arrived | fulfilled | cancelled | noshow
            $table->date('tanggal');
            $table->time('jam_mulai');                           // Appointment.start
            $table->time('jam_selesai');                         // Appointment.end
            $table->unsignedSmallInteger('durasi_menit');        // Appointment.minutesDuration
            $table->string('catatan', 255)->nullable();          // Appointment.comment
            $table->string('alasan_batal', 255)->nullable();     // Appointment.cancelationReason

            // Kunci unik hanya selama jadwal aktif (NULL saat dibatalkan/tidak hadir), sehingga
            // satu slot dokter & satu pasien-per-poli-per-hari tidak bisa dipesan ganda.
            $table->string('slot_key', 60)->nullable()->unique();
            $table->string('patient_day_key', 60)->nullable()->unique();

            $table->foreignId('visit_id')->nullable()->constrained('visits')->nullOnDelete();
            $table->string('satusehat_id', 64)->nullable();      // Appointment.id setelah sinkron (belum dipakai)

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['tanggal', 'status']);
            $table->index(['doctor_id', 'tanggal']);
            $table->index(['patient_id', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
