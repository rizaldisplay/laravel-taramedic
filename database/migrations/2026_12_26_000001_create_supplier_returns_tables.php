<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembelian & Pengadaan > Retur Pemasok.
 * - supplier_returns: retur barang dari satu penerimaan (GR) yang sudah diposting.
 *   Alur: draft --ajukan--> menunggu_persetujuan --(Pusat Persetujuan, jenis retur_pemasok)--> disetujui | ditolak;
 *   menunggu_persetujuan --tarik / dikembalikan--> draft. Stok berkurang (stock_ledger, jenis retur_pemasok) saat disetujui.
 * - supplier_return_items: batch yang diretur (salinan produk/satuan/batch dari item GR) + jumlah + alasan.
 * - supplier_return_logs: riwayat dokumen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                  // RTR-YYYYMMDD-0001
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('gudang', 100);
            $table->text('catatan')->nullable();
            $table->string('status', 30)->default('draft')->index(); // App\Enums\Pengadaan\StatusRetur
            $table->foreignId('approval_request_id')->nullable()->constrained('approval_requests')->nullOnDelete();
            $table->timestamp('diajukan_at')->nullable();
            $table->timestamp('diputuskan_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('goods_receipt_id');
            $table->index('supplier_id');
        });

        Schema::create('supplier_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_return_id')->constrained('supplier_returns')->cascadeOnDelete();
            $table->foreignId('goods_receipt_item_id')->constrained('goods_receipt_items')->restrictOnDelete();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->string('nomor_batch', 60);
            $table->date('tanggal_kedaluwarsa')->nullable();
            $table->unsignedInteger('jumlah');
            $table->string('alasan', 255);
            $table->timestamps();

            $table->unique(['supplier_return_id', 'goods_receipt_item_id'], 'supplier_return_items_unik');
            $table->index('goods_receipt_item_id');
        });

        Schema::create('supplier_return_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_return_id')->constrained('supplier_returns')->cascadeOnDelete();
            $table->string('aksi', 30);                             // App\Enums\Pengadaan\AksiRetur
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_return_logs');
        Schema::dropIfExists('supplier_return_items');
        Schema::dropIfExists('supplier_returns');
    }
};
