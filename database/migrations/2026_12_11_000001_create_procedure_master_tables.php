<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master tindakan (SATUSEHAT Procedure):
 * - procedures: Procedure.code = ICD-9-CM (+ SNOMED CT opsional), category = SNOMED dari kategori.
 *   KPTL = kode lokal penagihan. Tidak ada hapus, cukup nonaktif.
 * - procedure_tariffs: tarif per penjamin dengan masa berlaku (riwayat tarif tidak ditimpa).
 * - procedure_histories: riwayat perubahan yang ditampilkan di UI.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procedures', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 30)->unique();
            $table->string('nama', 255);
            $table->string('kategori', 30);
            $table->text('ringkasan')->nullable();
            // null = berlaku di semua unit.
            $table->foreignId('poli_id')->nullable()->constrained('polis');
            // Nilai SDMK `profesi` yang berwenang melakukan tindakan.
            $table->json('profesi')->nullable();
            $table->string('icd9cm_code', 10)->nullable();
            $table->string('icd9cm_versi', 20)->default('2010');
            $table->string('icd9cm_display', 255)->nullable();
            $table->string('kptl_code', 30)->nullable();
            $table->string('snomed_code', 20)->nullable();
            $table->string('snomed_display', 255)->nullable();
            $table->string('mapping_status', 20)->default('belum_dipetakan');
            $table->boolean('billable')->default(true);
            $table->boolean('butuh_bmhp')->default(false);
            $table->string('sumber', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['kategori', 'is_active']);
            $table->index('icd9cm_code');
        });

        Schema::create('procedure_tariffs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procedure_id')->constrained('procedures');
            $table->string('penjamin', 10);
            $table->decimal('nominal', 14, 2);
            $table->date('berlaku_mulai');
            // null = tarif yang berlaku saat ini.
            $table->date('berlaku_sampai')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['procedure_id', 'penjamin', 'berlaku_sampai']);
        });

        Schema::create('procedure_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procedure_id')->constrained('procedures');
            $table->string('aktivitas', 500);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['procedure_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procedure_histories');
        Schema::dropIfExists('procedure_tariffs');
        Schema::dropIfExists('procedures');
    }
};
