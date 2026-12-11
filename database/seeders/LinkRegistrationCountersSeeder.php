<?php

namespace Database\Seeders;

use App\Models\Counter;
use App\Models\Service;
use Illuminate\Database\Seeder;

/**
 * Hubungkan semua loket "Ruang Pendaftaran" yang aktif ke layanan kiosk
 * A (BPJS), B (Umum), C (Asuransi). Aman dijalankan berulang: hanya
 * menambah relasi yang belum ada, tidak menghapus apa pun.
 *
 *   php artisan db:seed --class=LinkRegistrationCountersSeeder
 */
class LinkRegistrationCountersSeeder extends Seeder
{
    public function run(): void
    {
        $serviceIds = Service::query()->whereIn('code', ['A', 'B', 'C'])->pluck('id');

        Counter::query()
            ->where('tipe', 'Ruang Pendaftaran')
            ->where('is_active', true)
            ->get()
            ->each(function (Counter $counter) use ($serviceIds): void {
                $result = $counter->services()->syncWithoutDetaching($serviceIds);
                $this->command?->info("{$counter->name}: +".count($result['attached']).' layanan');
            });
    }
}
