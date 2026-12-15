<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembelian & Pengadaan > Pesanan Pembelian (PO).
 * - purchase_orders: PO ke pemasok (draf -> diajukan ke Pusat Persetujuan -> disetujui -> diterima -> ditutup).
 *   Nilai uang dihitung server (subtotal dari item, total = subtotal - diskon + PPN).
 * - purchase_order_items: produk Master Farmasi + satuan + harga + jumlah (diterima diisi modul Penerimaan nanti).
 * - purchase_order_logs: riwayat dokumen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                  // PO-YYYYMMDD-0001
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('procurement_request_id')->nullable()->constrained('procurement_requests')->nullOnDelete();
            $table->string('gudang', 100);
            $table->date('tanggal_diharapkan')->nullable();
            $table->text('catatan')->nullable();
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('diskon', 15, 2)->default(0);
            $table->decimal('ppn', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->string('status', 30)->default('draft')->index(); // App\Enums\Pengadaan\StatusPesanan
            $table->foreignId('approval_request_id')->nullable()->constrained('approval_requests')->nullOnDelete();
            $table->timestamp('diajukan_at')->nullable();
            $table->timestamp('diputuskan_at')->nullable();
            $table->timestamp('ditutup_at')->nullable();
            $table->string('alasan_tutup', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('supplier_id');
            $table->index('procurement_request_id');
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->decimal('harga_satuan', 15, 2);
            $table->unsignedInteger('jumlah_dipesan');
            $table->unsignedInteger('jumlah_diterima')->default(0);
            $table->timestamps();

            $table->unique(['purchase_order_id', 'drug_product_id', 'satuan'], 'purchase_order_items_unik');
            $table->index('drug_product_id');
        });

        Schema::create('purchase_order_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->string('aksi', 30);                             // App\Enums\Pengadaan\AksiPesanan
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_logs');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
    }
};
