<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembelian & Pengadaan > Penerimaan Barang (Goods Receipt).
 * - goods_receipts: penerimaan dari PO (disetujui / diterima sebagian) atau pembelian langsung tanpa PO.
 *   Alur: draft --posting--> diposting (stok bertambah, PO diperbarui) | draft --batalkan--> dibatalkan.
 * - goods_receipt_items: satu baris per batch (produk + satuan + nomor batch + kedaluwarsa + jumlah).
 *   Satu item PO boleh diterima dalam beberapa batch; total per item PO tidak boleh melebihi sisa pesanan.
 * - stock_ledger: buku besar persediaan (jumlah bertanda, + masuk / - keluar). Saldo per gudang/produk/batch
 *   = SUM(jumlah). Saat ini hanya diisi posting penerimaan; modul persediaan lain menulis ke tabel yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                  // GR-YYYYMMDD-0001
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('gudang', 100);
            $table->date('tanggal_terima');
            $table->string('nomor_surat_jalan', 60)->nullable();
            $table->text('catatan')->nullable();
            $table->string('status', 20)->default('draft')->index(); // App\Enums\Pengadaan\StatusPenerimaan
            $table->timestamp('diposting_at')->nullable();
            $table->foreignId('diposting_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dibatalkan_at')->nullable();
            $table->string('alasan_batal', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('purchase_order_id');
            $table->index('supplier_id');
        });

        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->nullable()->constrained('purchase_order_items')->restrictOnDelete();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->string('nomor_batch', 60);
            $table->date('tanggal_kedaluwarsa');
            $table->unsignedInteger('jumlah');
            $table->decimal('harga_satuan', 15, 2)->nullable();
            $table->timestamps();

            $table->index('purchase_order_item_id');
            $table->index('drug_product_id');
        });

        Schema::create('stock_ledger', function (Blueprint $table) {
            $table->id();
            $table->string('gudang', 100);
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->string('nomor_batch', 60);
            $table->date('tanggal_kedaluwarsa')->nullable();
            $table->integer('jumlah');                              // + masuk, - keluar
            $table->string('jenis', 30);                            // penerimaan, ...
            $table->string('sumber_type', 60);                      // morph: goods_receipt_item, ...
            $table->unsignedBigInteger('sumber_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index(['gudang', 'drug_product_id', 'nomor_batch'], 'stock_ledger_saldo');
            $table->index(['sumber_type', 'sumber_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_ledger');
        Schema::dropIfExists('goods_receipt_items');
        Schema::dropIfExists('goods_receipts');
    }
};
