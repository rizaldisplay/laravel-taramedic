<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Perangkat publik (Mesin Antrean / Layar Antrean) yang dipasangkan lewat kode atau QR.
 * Perangkat memakai token acak di cookie HttpOnly; yang disimpan hanya hash-nya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('public_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('nama', 100);
            $table->string('jenis', 20);
            $table->string('unit', 50);
            $table->string('status', 20)->default('menunggu')->index();
            $table->string('kode_hash', 64)->nullable()->index();
            $table->timestamp('kode_kedaluwarsa_at')->nullable();
            $table->string('token_hash', 64)->nullable()->unique();
            $table->timestamp('terhubung_at')->nullable();
            $table->timestamp('terakhir_aktif_at')->nullable();
            $table->string('ip_terakhir', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->foreignId('dibuat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dicabut_at')->nullable();
            $table->foreignId('dicabut_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('public_devices');
    }
};
