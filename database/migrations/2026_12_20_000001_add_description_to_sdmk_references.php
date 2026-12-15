<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Keterangan untuk referensi SDMK (dipakai Master Divisi & Jabatan). Aditif. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sdmk_references', function (Blueprint $table) {
            $table->string('description', 255)->nullable()->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('sdmk_references', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};
