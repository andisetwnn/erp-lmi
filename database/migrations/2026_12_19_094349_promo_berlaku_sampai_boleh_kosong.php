<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Promo boleh tanpa tanggal selesai (19 Des 2026): diskon UM dari memo direksi
 * berlaku sejak tanggal memo sampai dinonaktifkan Admin Sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promo_penjualan', function (Blueprint $table) {
            $table->date('berlaku_sampai')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Promo tanpa tanggal selesai diberi tanggal hari ini supaya kolomnya bisa wajib lagi.
        DB::table('promo_penjualan')->whereNull('berlaku_sampai')->update(['berlaku_sampai' => now()->toDateString()]);

        Schema::table('promo_penjualan', function (Blueprint $table) {
            $table->date('berlaku_sampai')->nullable(false)->change();
        });
    }
};
