<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Master pasien tidak dihapus (rekam medis wajib disimpan, Permenkes 24/2022);
 * pasien dinonaktifkan dengan alasan (duplikat, meninggal, lainnya).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->string('alasan_nonaktif', 20)->nullable()->after('is_active');
            $table->string('catatan_nonaktif', 255)->nullable()->after('alasan_nonaktif');
            $table->timestamp('nonaktif_at')->nullable()->after('catatan_nonaktif');
            $table->foreignId('nonaktif_by')->nullable()->after('nonaktif_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('patients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('nonaktif_by');
            $table->dropColumn(['alasan_nonaktif', 'catatan_nonaktif', 'nonaktif_at']);
        });
    }
};
