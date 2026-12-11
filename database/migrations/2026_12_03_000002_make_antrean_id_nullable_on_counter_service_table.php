<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * counter_service menghubungkan loket dengan layanan. Kolom antrean_id belum
 * pernah diisi oleh kode mana pun (Counter::services()->sync() di panel
 * Kelola Loket), sehingga NOT NULL membuat penyimpanan loket selalu gagal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('counter_service', function (Blueprint $table): void {
            $table->unsignedBigInteger('antrean_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('counter_service', function (Blueprint $table): void {
            $table->unsignedBigInteger('antrean_id')->nullable(false)->change();
        });
    }
};
