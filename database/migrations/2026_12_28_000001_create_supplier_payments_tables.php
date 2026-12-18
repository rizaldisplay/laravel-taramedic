<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembelian & Pengadaan > Pembayaran (alokasi pembayaran ke faktur pemasok). Hanya mencatat keputusan
 * pembayaran; tidak ada transfer uang atau koneksi bank.
 * - supplier_payments: satu pembayaran ke satu pemasok (PAY-YYYYMMDD-0001).
 *   Alur: draft --ajukan--> menunggu_persetujuan --(Pusat Persetujuan, jenis pembayaran_pemasok)--> dialokasikan | ditolak;
 *   menunggu_persetujuan --tarik--> draft; draft --batalkan--> dibatalkan.
 * - supplier_payment_allocations: nominal per faktur. Saat diajukan nominal DICADANGKAN dari sisa faktur;
 *   saat disetujui menjadi baris supplier_invoice_payments dan mengurangi utang faktur.
 * - supplier_payment_logs: riwayat dokumen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                  // PAY-YYYYMMDD-0001
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->date('tanggal_bayar');
            $table->string('metode', 20);                           // App\Enums\Pengadaan\MetodeBayarPemasok
            $table->string('referensi', 100)->nullable();           // no. bukti transfer / giro
            $table->text('catatan')->nullable();
            $table->decimal('total', 15, 2)->default(0);
            $table->string('status', 30)->default('draft')->index(); // App\Enums\Pengadaan\StatusPembayaran
            $table->foreignId('approval_request_id')->nullable()->constrained('approval_requests')->nullOnDelete();
            $table->timestamp('diajukan_at')->nullable();
            $table->timestamp('diputuskan_at')->nullable();
            $table->timestamp('dibatalkan_at')->nullable();
            $table->string('alasan_batal', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('supplier_id');
        });

        Schema::create('supplier_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_payment_id')->constrained('supplier_payments')->cascadeOnDelete();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->restrictOnDelete();
            $table->decimal('jumlah', 15, 2);
            $table->timestamps();

            $table->unique(['supplier_payment_id', 'supplier_invoice_id'], 'supplier_payment_allocations_unik');
            $table->index('supplier_invoice_id');
        });

        Schema::create('supplier_payment_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_payment_id')->constrained('supplier_payments')->cascadeOnDelete();
            $table->string('aksi', 30);                             // App\Enums\Pengadaan\AksiPembayaran
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        // Pembayaran faktur kini selalu berasal dari dokumen pembayaran yang disetujui.
        Schema::table('supplier_invoice_payments', function (Blueprint $table) {
            $table->foreignId('supplier_payment_id')->nullable()->after('supplier_invoice_id')
                ->constrained('supplier_payments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('supplier_invoice_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_payment_id');
        });
        Schema::dropIfExists('supplier_payment_logs');
        Schema::dropIfExists('supplier_payment_allocations');
        Schema::dropIfExists('supplier_payments');
    }
};
