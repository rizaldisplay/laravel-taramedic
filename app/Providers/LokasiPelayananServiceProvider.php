<?php

namespace App\Providers;

use App\Models\ServiceLocation;
use App\Policies\LokasiPelayananPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class LokasiPelayananServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(ServiceLocation::class, LokasiPelayananPolicy::class);
        // LogLokasiPelayananChange ditemukan otomatis (event discovery); mendaftarkannya di sini membuat audit tercatat dua kali.
    }
}
