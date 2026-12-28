<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proyek terakhir yang dipilih tiap pengguna (28 Des 2026). Dulu proyek aktif hanya
 * diingat selama sesi, jadi setiap login ulang harus memilih lagi lewat sidebar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('proyek_terakhir_id')->nullable()->after('is_aktif')->constrained('proyek')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proyek_terakhir_id');
        });
    }
};
