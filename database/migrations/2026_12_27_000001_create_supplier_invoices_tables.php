<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembelian & Pengadaan > Faktur Pemasok (tagihan atas barang yang sudah diterima).
 * - supplier_invoices: satu faktur dari pemasok untuk satu penerimaan (GR) yang sudah diposting.
 *   Alur: draft --posting--> belum_dibayar --pembayaran--> dibayar_sebagian --> lunas;
 *   draft dihapus; faktur diposting tanpa pembayaran --batalkan (wajib alasan)--> dibatalkan.
 *   nomor = nomor internal (FKT-YYYYMMDD-0001); nomor_faktur = nomor pada dokumen pemasok
 *   (unik per pemasok di antara faktur yang tidak dibatalkan, dicek di service).
 * - supplier_invoice_items: baris GR yang ditagih (salinan produk/satuan/batch) + jumlah + harga faktur.
 *   Jumlah per baris GR <= diterima - retur (menunggu/disetujui) - faktur diposting lain.
 * - supplier_invoice_payments: pembayaran (hanya-tambah); dibayar di header = SUM(jumlah).
 * - supplier_invoice_logs: riwayat dokumen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                  // FKT-YYYYMMDD-0001
            $table->string('nomor_faktur', 60);                     // nomor dari pemasok
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('gudang', 100);
            $table->date('tanggal_faktur');
            $table->date('jatuh_tempo');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('diskon', 15, 2)->default(0);
            $table->decimal('ppn', 15, 2)->default(0);
            $table->decimal('total', 15, 2)->default(0);
            $table->decimal('dibayar', 15, 2)->default(0);
            $table->text('catatan')->nullable();
            $table->string('status', 20)->default('draft')->index(); // App\Enums\Pengadaan\StatusFaktur
            $table->timestamp('diposting_at')->nullable();
            $table->foreignId('diposting_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dibatalkan_at')->nullable();
            $table->string('alasan_batal', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('goods_receipt_id');
            $table->index(['supplier_id', 'nomor_faktur']);
            $table->index('jatuh_tempo');
        });

        Schema::create('supplier_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->cascadeOnDelete();
            $table->foreignId('goods_receipt_item_id')->constrained('goods_receipt_items')->restrictOnDelete();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->string('nomor_batch', 60);
            $table->unsignedInteger('jumlah');
            $table->decimal('harga_satuan', 15, 2);
            $table->timestamps();

            $table->unique(['supplier_invoice_id', 'goods_receipt_item_id'], 'supplier_invoice_items_unik');
            $table->index('goods_receipt_item_id');
        });

        Schema::create('supplier_invoice_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->cascadeOnDelete();
            $table->date('tanggal_bayar');
            $table->decimal('jumlah', 15, 2);
            $table->string('metode', 20);                           // App\Enums\Pengadaan\MetodeBayarPemasok
            $table->string('referensi', 100)->nullable();           // no. bukti transfer / giro
            $table->string('catatan', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('supplier_invoice_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->cascadeOnDelete();
            $table->string('aksi', 30);                             // App\Enums\Pengadaan\AksiFaktur
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_logs');
        Schema::dropIfExists('supplier_invoice_payments');
        Schema::dropIfExists('supplier_invoice_items');
        Schema::dropIfExists('supplier_invoices');
    }
};
