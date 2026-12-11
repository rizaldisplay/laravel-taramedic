<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Loket milik unit/poli mana. Dipakai layar monitor per unit agar hanya
 * menampilkan & menyuarakan panggilan dari loket unit tersebut.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('counters', function (Blueprint $table): void {
            $table->foreignId('poli_id')->nullable()->after('tipe')->constrained('polis')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('counters', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('poli_id');
        });
    }
};
