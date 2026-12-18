<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persediaan > Obat / Alkes & BMHP: stok minimum (reorder point) per produk, dalam SATUAN DASAR produk,
 * dibandingkan dengan saldo agregat semua gudang. Kosong = tidak dipantau.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('drug_products', function (Blueprint $table) {
            $table->unsignedInteger('stok_minimum')->nullable()->after('satuan_dasar');
        });
    }

    public function down(): void
    {
        Schema::table('drug_products', function (Blueprint $table) {
            $table->dropColumn('stok_minimum');
        });
    }
};
