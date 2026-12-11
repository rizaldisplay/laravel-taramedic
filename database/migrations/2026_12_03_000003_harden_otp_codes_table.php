<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * OTP kini disimpan sebagai hash (butuh kolom lebih panjang) dan jumlah
 * percobaan salah dicatat agar kode tidak bisa ditebak beruntun.
 */
return new class extends Migration
{
    public function up(): void
    {
        // OTP lama tersimpan polos dan tidak bisa dicocokkan dengan hash: nonaktifkan.
        DB::table('otp_codes')->where('is_used', false)->update(['is_used' => true]);

        Schema::table('otp_codes', function (Blueprint $table): void {
            $table->string('otp', 255)->change();
            $table->unsignedTinyInteger('attempts')->default(0)->after('otp');
        });
    }

    public function down(): void
    {
        DB::table('otp_codes')->delete();

        Schema::table('otp_codes', function (Blueprint $table): void {
            $table->dropColumn('attempts');
            $table->string('otp', 6)->change();
        });
    }
};
