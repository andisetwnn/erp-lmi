<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data legal per unit mengikuti Excel tim legal (2 Des 2026): PBG, sertifikat
 * (satu unit bisa dua bidang), NOP PBB, nomor akta PPJB/AJB, dan balik nama.
 * Tanggal akad dan bank tetap dibaca dari SPR, tidak disalin ke sini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sertifikat', function (Blueprint $table) {
            $table->string('pbg_nomor', 80)->nullable()->after('rumah_id');
            $table->date('pbg_tanggal')->nullable()->after('pbg_nomor');
            $table->string('nib_2', 80)->nullable()->after('nib');
            $table->decimal('luas_sertifikat_2', 8, 2)->nullable()->after('luas_sertifikat');
            $table->string('nop_pbb', 40)->nullable()->after('tanggal_terbit');
            $table->string('ppjb_nomor', 40)->nullable()->after('nop_pbb');
            $table->string('ppat', 60)->nullable()->after('ppjb_nomor');
            $table->string('ajb_nomor', 40)->nullable()->after('ppat');
            $table->date('ajb_tanggal')->nullable()->after('ajb_nomor');
            $table->date('balik_nama_tanggal')->nullable()->after('ajb_tanggal');
            $table->string('balik_nama_kode', 40)->nullable()->after('balik_nama_tanggal');
        });
    }

    public function down(): void
    {
        Schema::table('sertifikat', function (Blueprint $table) {
            $table->dropColumn([
                'pbg_nomor', 'pbg_tanggal', 'nib_2', 'luas_sertifikat_2', 'nop_pbb', 'ppjb_nomor',
                'ppat', 'ajb_nomor', 'ajb_tanggal', 'balik_nama_tanggal', 'balik_nama_kode',
            ]);
        });
    }
};
