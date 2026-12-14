<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rekap per SPK tiap unggahan (14 Des 2026): progres rata-rata unitnya saat itu,
 * plus rencana & keterangan dari sheet REKAP. Dasar laporan Rekap Progress
 * Mingguan — "minggu lalu" dibaca dari unggahan sebelumnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('progres_teknik_unggahan', function (Blueprint $table) {
            $table->json('rekap_spk')->nullable()->after('ringkasan');
        });
    }

    public function down(): void
    {
        Schema::table('progres_teknik_unggahan', function (Blueprint $table) {
            $table->dropColumn('rekap_spk');
        });
    }
};
