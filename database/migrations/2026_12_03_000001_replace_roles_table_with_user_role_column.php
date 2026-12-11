<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Menyatukan sistem peran: tabel roles + role_user (API) dan enum UserRole
 * (panel NAVA) diganti satu kolom users.role dengan nilai yang sama seperti
 * frontend: admin, dokter, perawat, farmasi.
 */
return new class extends Migration
{
    /** Pemetaan slug lama -> peran baru. */
    private const LEGACY_SLUGS = [
        'super_admin' => 'admin',
        'administrator' => 'admin',
        'admin' => 'admin',
        'dokter' => 'dokter',
        'apoteker' => 'farmasi',
        'petugas_pendaftaran' => 'perawat',
    ];

    /** Prioritas bila satu user punya beberapa peran lama. */
    private const PRIORITY = ['admin', 'dokter', 'farmasi', 'perawat'];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'role')) {
                $table->string('role', 20)->default('perawat')->index()->after('password');
            }

            if (! Schema::hasColumn('users', 'remember_token')) {
                $table->rememberToken();
            }
        });

        if (Schema::hasTable('role_user') && Schema::hasTable('roles')) {
            $legacy = DB::table('role_user')
                ->join('roles', 'roles.id', '=', 'role_user.role_id')
                ->get(['role_user.user_id', 'roles.slug'])
                ->groupBy('user_id');

            foreach ($legacy as $userId => $rows) {
                $mapped = $rows->pluck('slug')->map(fn (string $slug) => self::LEGACY_SLUGS[$slug] ?? null)->filter();
                $role = collect(self::PRIORITY)->first(fn (string $r) => $mapped->contains($r));

                if ($role !== null) {
                    DB::table('users')->where('id', $userId)->update(['role' => $role]);
                }
            }
        }

        Schema::dropIfExists('role_user');
        Schema::dropIfExists('roles');
    }

    public function down(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::create('role_user', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['user_id', 'role_id']);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['role']);
            $table->dropColumn(['role', 'remember_token']);
        });
    }
};
