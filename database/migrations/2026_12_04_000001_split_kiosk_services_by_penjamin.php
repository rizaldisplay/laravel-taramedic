<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Antrean kiosk dibagi per penjamin, mengikuti UI mesin antrean:
 * A = BPJS, B = Umum, C = Asuransi (sebelumnya A = Pasien Baru, B = Pasien Lama).
 * Kode layanan tetap, sehingga tiket lama tetap terhubung.
 *
 * Hanya menyentuh database yang sudah berisi layanan (instalasi lama);
 * database baru diisi oleh QueueSystemSeeder.
 */
return new class extends Migration
{
    private const SERVICES = [
        'A' => ['name' => 'Pasien BPJS', 'estimated_minutes' => 10, 'sort_order' => 1],
        'B' => ['name' => 'Pasien Umum', 'estimated_minutes' => 8, 'sort_order' => 2],
        'C' => ['name' => 'Pasien Asuransi', 'estimated_minutes' => 10, 'sort_order' => 3],
    ];

    public function up(): void
    {
        if (! DB::table('services')->whereIn('code', ['A', 'B'])->exists()) {
            return;
        }

        $now = now();

        foreach (self::SERVICES as $code => $attributes) {
            $exists = DB::table('services')->where('code', $code)->exists();

            if ($exists) {
                DB::table('services')->where('code', $code)->update([
                    'name' => $attributes['name'],
                    'sort_order' => $attributes['sort_order'],
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('services')->insert([
                    'code' => $code,
                    ...$attributes,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('services')->where('code', 'A')->update(['name' => 'Pasien Baru']);
        DB::table('services')->where('code', 'B')->update(['name' => 'Pasien Lama']);

        // Layanan C hanya dihapus bila belum pernah dipakai tiket.
        $c = DB::table('services')->where('code', 'C')->first();

        if ($c !== null && ! DB::table('queue_tickets')->where('service_id', $c->id)->exists()) {
            DB::table('services')->where('id', $c->id)->delete();
        }
    }
};
