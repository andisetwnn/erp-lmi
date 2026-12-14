<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asal SPK (10 Des 2026): "erp" dibuat lewat alur permintaan → persetujuan,
 * "excel" dicatat dari REKAP di Excel progres Admin Teknik. Unggahan Excel hanya
 * menyinkronkan SPK yang asalnya Excel, tidak pernah menimpa SPK buatan ERP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spk', function (Blueprint $table) {
            $table->string('sumber', 10)->default('erp')->after('jenis');
        });
    }

    public function down(): void
    {
        Schema::table('spk', function (Blueprint $table) {
            $table->dropColumn('sumber');
        });
    }
};
