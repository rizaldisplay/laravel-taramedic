<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loket pemanggil = tabel counters (counter_id). Tabel antreans tidak lagi
 * dipakai saat memanggil, jadi queue_calls.antrean_id tidak boleh wajib.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_calls', function (Blueprint $table): void {
            $table->unsignedBigInteger('antrean_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('queue_calls', function (Blueprint $table): void {
            $table->unsignedBigInteger('antrean_id')->nullable(false)->change();
        });
    }
};
