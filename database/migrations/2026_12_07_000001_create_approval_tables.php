<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pusat Persetujuan: alur persetujuan bertahap (berversi) per jenis dokumen
 * dan pengajuan dokumen yang melewati alur tersebut.
 *
 * Rantai tahap tiap pengajuan disalin dari versi alur yang terbit saat
 * diajukan, sehingga mengubah alur tidak mengubah pengajuan yang berjalan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_flows', function (Blueprint $table) {
            $table->id();
            $table->string('nama', 150);
            // Salinan kerja (bisa berupa draf yang belum terbit).
            $table->json('jenis_dokumen');
            $table->json('tahapan');
            $table->boolean('aktif')->default(false);
            $table->unsignedInteger('versi_terbit')->nullable();
            $table->boolean('ada_draf')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('approval_flow_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_flow_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('versi');
            $table->string('nama', 150);
            $table->json('jenis_dokumen');
            $table->json('tahapan');
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at');
            $table->unique(['approval_flow_id', 'versi']);
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();
            $table->string('jenis_dokumen', 50);
            $table->nullableMorphs('subject');
            $table->string('nomor_dokumen', 60);
            $table->string('judul', 200);
            $table->text('ringkasan')->nullable();
            $table->string('unit_pengaju', 120)->nullable();
            $table->string('tautan', 255)->nullable();
            $table->string('status', 20);
            $table->unsignedSmallInteger('tahap_aktif')->nullable();
            $table->foreignId('approval_flow_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('flow_versi');
            $table->foreignId('pengaju_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'jenis_dokumen']);
            $table->index('pengaju_id');
        });

        Schema::create('approval_request_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('urutan');
            $table->string('nama_tahap', 100);
            $table->string('status', 20);
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('catatan', 500)->nullable();
            $table->timestamps();
            $table->unique(['approval_request_id', 'urutan']);
        });

        // Siapa yang boleh memutuskan tiap tahap: peran (admin/dokter/...) atau pengguna tertentu.
        Schema::create('approval_request_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('urutan');
            $table->string('target_type', 20);
            $table->string('target_value', 50);
            $table->index(['approval_request_id', 'urutan']);
            $table->index(['target_type', 'target_value']);
        });

        Schema::create('approval_request_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('urutan')->nullable();
            $table->string('nama_tahap', 100)->nullable();
            $table->string('aksi', 30);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('created_at');
            $table->index('approval_request_id');
            $table->index(['user_id', 'aksi']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_request_logs');
        Schema::dropIfExists('approval_request_targets');
        Schema::dropIfExists('approval_request_steps');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('approval_flow_versions');
        Schema::dropIfExists('approval_flows');
    }
};
