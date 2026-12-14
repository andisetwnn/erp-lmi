<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Progres bangunan disimpan dua angka di belakang koma (10 Des 2026), persis seperti
 * Excel progres Admin Teknik. Dengan bilangan bulat, 79,98% tersimpan 80% dan unit
 * itu masuk tab Mikro (80–100%) padahal belum sampai 80%.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rumah', function (Blueprint $table) {
            $table->decimal('progres_fisik', 5, 2)->default(0)->change();
        });

        Schema::table('rumah_progres_log', function (Blueprint $table) {
            $table->decimal('progres_dari', 5, 2)->nullable()->change();
            $table->decimal('progres_ke', 5, 2)->change();
        });
    }

    public function down(): void
    {
        Schema::table('rumah', function (Blueprint $table) {
            $table->unsignedTinyInteger('progres_fisik')->default(0)->change();
        });

        Schema::table('rumah_progres_log', function (Blueprint $table) {
            $table->unsignedTinyInteger('progres_dari')->nullable()->change();
            $table->unsignedTinyInteger('progres_ke')->change();
        });
    }
};
