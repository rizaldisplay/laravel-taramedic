<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persediaan > Saldo & Batch. Saldo lot tetap dihitung dari stock_ledger (SUM jumlah per gudang/produk/satuan/batch);
 * tabel ini hanya menyimpan keadaan lot yang tidak bisa diturunkan dari ledger:
 * - stock_lots: satu baris per lot (dibuat saat pertama kali diblokir/direservasi), status blokir + alasan.
 *   Juga dipakai sebagai baris kunci (lockForUpdate) saat membuat reservasi.
 * - stock_reservations: penahanan stok manual per lot. Status aktif -> dilepas (alasan wajib). Reservasi aktif
 *   mengurangi stok tersedia (StokService::dicadangkan), termasuk untuk retur pemasok.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_lots', function (Blueprint $table) {
            $table->id();
            $table->string('gudang', 100);                          // = warehouses.nama (ikut diganti saat gudang berganti nama)
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->string('nomor_batch', 60);
            $table->boolean('is_blocked')->default(false);
            $table->string('alasan_blokir', 500)->nullable();       // alasan perubahan status terakhir
            $table->timestamp('diblokir_at')->nullable();
            $table->foreignId('diblokir_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['gudang', 'drug_product_id', 'satuan', 'nomor_batch'], 'stock_lots_kunci');
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_lot_id')->constrained('stock_lots')->restrictOnDelete();
            $table->unsignedInteger('jumlah');
            $table->string('referensi_tipe', 50);                   // mis. resep, order farmasi, tindakan
            $table->string('referensi_kode', 60);
            $table->string('catatan', 500)->nullable();
            $table->string('status', 20)->default('aktif')->index(); // App\Enums\Persediaan\StatusReservasi
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dilepas_at')->nullable();
            $table->foreignId('dilepas_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('alasan_lepas', 500)->nullable();
            $table->timestamps();

            $table->index(['stock_lot_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('stock_lots');
    }
};
