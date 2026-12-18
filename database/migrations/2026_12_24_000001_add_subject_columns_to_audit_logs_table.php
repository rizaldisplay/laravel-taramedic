<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak audit per data: kolom subject (jenis + id data yang disentuh) agar riwayat satu pasien /
 * kunjungan / SDMK bisa ditelusuri tanpa membongkar payload JSON. Ditambah indeks untuk filter
 * yang umum dipakai saat audit (aksi, pengguna, rentang waktu).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('subject_type', 100)->nullable()->after('description');
            $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');

            $table->index(['subject_type', 'subject_id', 'created_at'], 'audit_logs_subject_idx');
            $table->index(['action', 'created_at'], 'audit_logs_action_idx');
            $table->index(['user_id', 'created_at'], 'audit_logs_user_idx');
            $table->index('created_at', 'audit_logs_created_at_idx');
        });

        // Log pasien yang sudah ada: subject diisi dari payload.patient_id.
        DB::table('audit_logs')->where('action', 'like', 'patient.%')->whereNull('subject_id')
            ->orderBy('id')->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    $id = json_decode((string) $row->payload, true)['patient_id'] ?? null;
                    if (is_numeric($id)) {
                        DB::table('audit_logs')->where('id', $row->id)
                            ->update(['subject_type' => 'App\\Models\\Patient', 'subject_id' => (int) $id]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('audit_logs_subject_idx');
            $table->dropIndex('audit_logs_action_idx');
            $table->dropIndex('audit_logs_user_idx');
            $table->dropIndex('audit_logs_created_at_idx');
            $table->dropColumn(['subject_type', 'subject_id']);
        });
    }
};
