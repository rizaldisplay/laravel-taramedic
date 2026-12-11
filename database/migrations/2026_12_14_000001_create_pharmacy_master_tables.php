<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Master Data Farmasi (halaman features/data-master/farmasi):
 * - pharmacy_references: referensi kanonis + formularium + obat khusus + template racikan.
 * - pharmacy_manufacturers: produsen.
 * - drug_product_packagings: konversi kemasan produk.
 * - kolom tambahan drug_products & drug_prices (tabel lama tetap dipakai endpoint /farmasi/*).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pharmacy_references', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 30);                       // App\Enums\Farmasi\JenisReferensiFarmasi
            $table->string('kode', 40);
            $table->string('nama', 255);
            $table->text('keterangan')->nullable();
            $table->json('meta')->nullable();                  // flag/atribut per jenis (lihat PharmacyReference)
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['jenis', 'kode']);
            $table->index(['jenis', 'is_active']);
        });

        Schema::create('pharmacy_manufacturers', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();              // MFR-000001, otomatis
            $table->string('nama', 150);
            $table->string('negara_asal', 80)->nullable();
            $table->string('telepon', 30)->nullable();
            $table->string('email', 150)->nullable();
            $table->text('alamat')->nullable();
            $table->string('pemasok_kode', 30)->nullable();    // perusahaan yang juga pemasok (master Pembelian)
            $table->string('pemasok_nama', 150)->nullable();
            $table->text('keterangan')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('nama');
        });

        Schema::table('drug_products', function (Blueprint $table) {
            $table->string('kfa_code', 30)->nullable()->change(); // produk baru boleh belum punya KFA
            $table->string('kelas', 10)->default('Obat')->index();
            $table->string('jenis_produk', 20)->default('Generik');
            $table->string('golongan', 60)->nullable();
            $table->string('kategori', 100)->nullable();
            $table->string('satuan_dasar', 30)->nullable();
            $table->foreignId('manufacturer_id')->nullable()->constrained('pharmacy_manufacturers')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('drug_product_packagings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('drug_product_id')->constrained('drug_products')->restrictOnDelete();
            $table->string('satuan', 30);                      // Strip, Box, ...
            $table->string('kode', 30);                        // STRIP, BOX, ...
            $table->unsignedInteger('isi');                    // jumlah satuan dasar per kemasan
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['drug_product_id', 'is_active']);
        });

        Schema::table('drug_prices', function (Blueprint $table) {
            $table->decimal('diskon_persen', 5, 2)->default(0);
            $table->decimal('pajak_persen', 5, 2)->default(0);
            $table->string('jenis_pajak', 10)->default('none');
            $table->string('perlakuan_pajak', 40)->default('Pajak di Luar Pendapatan');
            $table->timestamp('diarsipkan_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('drug_prices', function (Blueprint $table) {
            $table->dropColumn(['diskon_persen', 'pajak_persen', 'jenis_pajak', 'perlakuan_pajak', 'diarsipkan_at']);
        });

        Schema::dropIfExists('drug_product_packagings');

        // kfa_code kembali wajib: produk tanpa KFA diisi kode lokal agar tidak melanggar NOT NULL.
        DB::table('drug_products')->whereNull('kfa_code')->update(['kfa_code' => DB::raw('kode_lokal')]);

        Schema::table('drug_products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('manufacturer_id');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropIndex(['kelas']);
            $table->dropColumn(['kelas', 'jenis_produk', 'golongan', 'kategori', 'satuan_dasar']);
            $table->string('kfa_code', 30)->nullable(false)->change();
        });

        Schema::dropIfExists('pharmacy_manufacturers');
        Schema::dropIfExists('pharmacy_references');
    }
};
