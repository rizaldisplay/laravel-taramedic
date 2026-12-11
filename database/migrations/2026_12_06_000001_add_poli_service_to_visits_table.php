<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pelayanan di poli rawat jalan (FHIR R4 Encounter): nomor antrean poli,
 * waktu panggil/mulai/selesai layanan, dan riwayat panggilan ke ruang poli.
 * Hanya menambah kolom/tabel; nilai lama tetap utuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->string('nomor_antrean_poli', 12)->nullable()->after('ticket_id');
            $table->unsignedSmallInteger('call_count')->default(0)->after('status');
            $table->timestamp('called_at')->nullable()->after('call_count');
            $table->timestamp('served_at')->nullable()->after('called_at');
            $table->timestamp('finished_at')->nullable()->after('served_at');
            $table->timestamp('cancelled_at')->nullable()->after('finished_at');
            $table->string('alasan_batal', 255)->nullable()->after('cancelled_at');
            $table->foreignId('handled_by')->nullable()->after('alasan_batal')->constrained('users')->nullOnDelete();

            $table->index(['poli_id', 'visit_date', 'status'], 'visits_poli_worklist_idx');
            $table->unique(['poli_id', 'visit_date', 'nomor_antrean_poli'], 'visits_poli_queue_number_unique');
        });

        Schema::create('visit_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visit_id')->constrained('visits')->cascadeOnDelete();
            $table->foreignId('poli_id')->constrained('polis');
            $table->foreignId('service_location_id')->nullable()->constrained('service_locations')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('called_at');
            $table->timestamps();

            $table->index(['poli_id', 'called_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('visit_calls');

        Schema::table('visits', function (Blueprint $table) {
            $table->dropUnique('visits_poli_queue_number_unique');
            $table->dropIndex('visits_poli_worklist_idx');
            $table->dropConstrainedForeignId('handled_by');
            $table->dropColumn(['nomor_antrean_poli', 'call_count', 'called_at', 'served_at', 'finished_at', 'cancelled_at', 'alasan_batal']);
        });
    }
};
