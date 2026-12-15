<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengguna & Hak Akses: status akun (nonaktif = tidak bisa login, token ditolak) dan
 * penempatan staf (profesi, jabatan, unit kerja dari master Unit/Poli). Akun tidak dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_active')->default(true)->index()->after('role');
            $table->string('profesi', 80)->nullable()->after('is_active');
            $table->string('jabatan', 80)->nullable()->after('profesi');
            $table->foreignId('unit_kerja_id')->nullable()->after('jabatan')->constrained('polis')->nullOnDelete();
            $table->timestamp('nonaktif_at')->nullable()->after('unit_kerja_id');
            $table->foreignId('nonaktif_by')->nullable()->after('nonaktif_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('nonaktif_by');
            $table->dropConstrainedForeignId('unit_kerja_id');
            $table->dropIndex(['is_active']);
            $table->dropColumn(['is_active', 'profesi', 'jabatan', 'nonaktif_at']);
        });
    }
};
