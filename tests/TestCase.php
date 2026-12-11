<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Test tidak bergantung pada aset hasil `npm run build`.
        $this->withoutVite();

        // Migrasi counters mengisi "Loket 1-4" dari config/registration.php;
        // test membuat loketnya sendiri, jadi mulai dari tabel kosong.
        if (isset($this->app) && in_array(RefreshDatabase::class, class_uses_recursive($this), true)
            && Schema::hasTable('counters')) {
            DB::table('counters')->delete();
        }
    }
}
