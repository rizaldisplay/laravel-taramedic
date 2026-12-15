<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembelian & Pengadaan > Pemasok & Mapping.
 * - suppliers: master pemasok (vendor). Tidak dihapus, hanya diarsipkan (nonaktif), karena akan dirujuk PO/faktur.
 * - supplier_products: produk (drug_products) yang dipasok pemasok + harga beli, satuan, MOQ, lead time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();                // SUP-000001 otomatis bila kosong
            $table->string('nama', 150);
            $table->string('jenis', 30);                         // App\Enums\Pengadaan\JenisPemasok
            $table->string('telepon', 20)->nullable();
            $table->string('email', 150)->nullable();
            $table->string('alamat', 255)->nullable();
            $table->unsignedSmallInteger('tempo_hari')->default(30);
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('supplier_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->decimal('harga_beli', 15, 2);
            $table->unsignedInteger('moq')->default(0);
            $table->unsignedSmallInteger('lead_time_hari')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['supplier_id', 'drug_product_id', 'satuan']);
            $table->index('drug_product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_products');
        Schema::dropIfExists('suppliers');
    }
};
