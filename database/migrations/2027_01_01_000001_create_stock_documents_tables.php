<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persediaan > Transaksi Stok: dokumen yang mengubah stock_ledger di luar penerimaan/retur pemasok.
 * - stock_documents: satu dokumen per jenis (App\Enums\Persediaan\JenisTransaksiStok) di satu gudang (+ gudang tujuan
 *   untuk transfer). Saldo awal, pengeluaran, transfer diposting langsung; opname & koreksi (Penyesuaian Stok) dan
 *   pemusnahan lewat Pusat Persetujuan. Alur: draft -> diposting | menunggu_persetujuan -> diposting | ditolak.
 * - stock_document_items: baris per lot. `jumlah` = kuantitas (koreksi: bertanda, + tambah / - kurang);
 *   opname menyimpan `stok_fisik` dan `stok_sistem` (snapshot saat diajukan), mutasi = fisik - sistem.
 * - stock_document_logs: riwayat dokumen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_documents', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                   // OB-/OUT-/TR-/OP-/ADJ-/DSP-YYYYMMDD-0001
            $table->string('jenis', 20)->index();                    // JenisTransaksiStok
            $table->string('area', 20);                              // obat | alkes_bmhp (kelas produk yang boleh)
            $table->string('gudang', 100);                           // = warehouses.nama
            $table->string('gudang_tujuan', 100)->nullable();        // transfer
            $table->date('tanggal');
            $table->text('catatan')->nullable();
            $table->string('status', 30)->default('draft')->index(); // StatusDokumenStok
            $table->foreignId('approval_request_id')->nullable()->constrained('approval_requests')->nullOnDelete();
            $table->timestamp('diajukan_at')->nullable();
            $table->timestamp('diposting_at')->nullable();
            $table->foreignId('diposting_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['area', 'status']);
        });

        Schema::create('stock_document_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_document_id')->constrained('stock_documents')->cascadeOnDelete();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->string('nomor_batch', 60);
            $table->date('tanggal_kedaluwarsa')->nullable();
            $table->integer('jumlah')->default(0);                   // opname: diisi selisih saat diajukan
            $table->unsignedInteger('stok_fisik')->nullable();       // opname
            $table->integer('stok_sistem')->nullable();              // opname: snapshot saat diajukan
            $table->decimal('harga_satuan', 15, 2)->nullable();      // saldo awal (nilai unit)
            $table->string('alasan', 255)->nullable();
            $table->timestamps();

            $table->index('drug_product_id');
        });

        Schema::create('stock_document_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_document_id')->constrained('stock_documents')->cascadeOnDelete();
            $table->string('aksi', 20);                              // AksiDokumenStok
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('stock_document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_document_logs');
        Schema::dropIfExists('stock_document_items');
        Schema::dropIfExists('stock_documents');
    }
};
