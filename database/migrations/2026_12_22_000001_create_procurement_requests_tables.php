<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembelian & Pengadaan > Permintaan Pengadaan.
 * - procurement_requests: kebutuhan barang (draf -> diajukan ke Pusat Persetujuan -> disetujui/ditolak -> PO).
 * - procurement_request_items: produk Master Farmasi + satuan + jumlah (diterima/dialokasikan diisi modul penerimaan nanti).
 * - procurement_request_logs: riwayat permintaan (dibuat, diajukan, ditarik, dikembalikan, disetujui, ditolak).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('procurement_requests', function (Blueprint $table) {
            $table->id();
            $table->string('nomor', 30)->unique();                 // PR-YYYYMMDD-0001
            $table->string('gudang', 100);
            $table->string('dibutuhkan_untuk', 150)->nullable();
            $table->string('prioritas', 10)->default('normal');    // App\Enums\Pengadaan\PrioritasPermintaan
            $table->date('dibutuhkan_pada')->nullable();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->text('catatan')->nullable();
            $table->string('status', 30)->default('draft')->index(); // App\Enums\Pengadaan\StatusPermintaan
            $table->foreignId('approval_request_id')->nullable()->constrained('approval_requests')->nullOnDelete();
            $table->timestamp('diajukan_at')->nullable();
            $table->timestamp('diputuskan_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('procurement_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procurement_request_id')->constrained('procurement_requests')->cascadeOnDelete();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);
            $table->unsignedInteger('jumlah_diminta');
            $table->unsignedInteger('jumlah_diterima')->default(0);
            $table->unsignedInteger('jumlah_dialokasikan')->default(0);
            $table->timestamps();

            $table->unique(['procurement_request_id', 'drug_product_id', 'satuan'], 'procurement_request_items_unik');
            $table->index('drug_product_id');
        });

        Schema::create('procurement_request_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('procurement_request_id')->constrained('procurement_requests')->cascadeOnDelete();
            $table->string('aksi', 30);                           // App\Enums\Pengadaan\AksiPermintaan
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('catatan', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('procurement_request_logs');
        Schema::dropIfExists('procurement_request_items');
        Schema::dropIfExists('procurement_requests');
    }
};
