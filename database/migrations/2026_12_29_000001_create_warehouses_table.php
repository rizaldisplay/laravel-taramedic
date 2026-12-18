<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Persediaan > Gudang (master lokasi penyimpanan).
 * Dokumen pengadaan dan stock_ledger tetap menyimpan NAMA gudang di kolom `gudang` (string); master ini
 * menjadi sumber pilihan yang sah. Mengganti nama gudang ikut memperbarui kolom `gudang` di semua tabel itu.
 * Data awal: setiap nama gudang yang sudah dipakai dokumen dijadikan master; bila belum ada sama sekali,
 * dibuat "Depo Farmasi" (nilai bawaan form pengadaan).
 */
return new class extends Migration
{
    private const TABEL_DOKUMEN = ['procurement_requests', 'purchase_orders', 'goods_receipts', 'stock_ledger', 'supplier_returns', 'supplier_invoices'];

    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->string('kode', 20)->unique();
            $table->string('nama', 100)->unique();      // = nilai kolom `gudang` di dokumen & ledger
            $table->string('tipe', 30);                 // App\Enums\Persediaan\TipeGudang
            $table->string('lokasi', 150);
            $table->text('catatan')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        $nama = collect(self::TABEL_DOKUMEN)
            ->filter(fn (string $t) => Schema::hasTable($t))
            ->flatMap(fn (string $t) => DB::table($t)->select('gudang')->distinct()->pluck('gudang'))
            ->map(fn ($n) => trim((string) $n))->filter()
            ->unique(fn (string $n) => mb_strtolower($n))->sort()->values();
        if ($nama->isEmpty()) {
            $nama = collect(['Depo Farmasi']);
        }

        $sekarang = now();
        $urut = 1;
        $baris = $nama->map(function (string $n) use (&$urut, $sekarang) {
            $farmasi = str_contains(mb_strtolower($n), 'farmasi');

            return [
                'kode' => mb_strtolower($n) === 'depo farmasi' ? 'GDF' : 'GD-'.str_pad((string) $urut++, 3, '0', STR_PAD_LEFT),
                'nama' => mb_substr($n, 0, 100),
                'tipe' => $farmasi ? 'farmasi' : 'umum',
                'lokasi' => 'Klinik',
                'is_active' => true,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ];
        });
        DB::table('warehouses')->insert($baris->all());
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouses');
    }
};
