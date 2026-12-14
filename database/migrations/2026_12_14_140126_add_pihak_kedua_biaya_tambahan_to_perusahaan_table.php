<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Biaya tambahan unit (14 Des 2026): Surat Pernyataan konsumen dan SPR Lembar Kedua
 * (jadwal termin) menyebut pekerjaannya dan Pihak Kedua yang mengerjakan serta
 * menerima transfernya. Pihak Kedua selalu sama, jadi disimpan sekali di perusahaan.
 * Isian awal diambil dari berkas SPR Admin Sales; bisa diubah di Master Perusahaan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perusahaan', function (Blueprint $table) {
            $table->string('uraian_biaya_tambahan', 150)->nullable()->after('no_telepon');
            $table->string('pihak_kedua_nama')->nullable()->after('uraian_biaya_tambahan');
            $table->string('pihak_kedua_alamat', 500)->nullable()->after('pihak_kedua_nama');
            $table->string('pihak_kedua_telepon', 30)->nullable()->after('pihak_kedua_alamat');
            $table->string('pihak_kedua_bank', 100)->nullable()->after('pihak_kedua_telepon');
            $table->string('pihak_kedua_no_rekening', 50)->nullable()->after('pihak_kedua_bank');
        });

        DB::table('perusahaan')->whereNull('pihak_kedua_nama')->update([
            'uraian_biaya_tambahan' => 'pekerjaan retaining wall',
            'pihak_kedua_nama' => 'PT Delta Cakung Intisejahtera',
            'pihak_kedua_alamat' => 'Jl. Raya Penggilingan RT 007/008, Penggilingan, Cakung, Kota Adm. Jakarta Timur, DKI Jakarta',
            'pihak_kedua_telepon' => '0811-1355-988',
            'pihak_kedua_bank' => 'Bank BTN Cabang Ciputat',
            'pihak_kedua_no_rekening' => '00044.01.88.000694.5',
        ]);
    }

    public function down(): void
    {
        Schema::table('perusahaan', function (Blueprint $table) {
            $table->dropColumn([
                'uraian_biaya_tambahan', 'pihak_kedua_nama', 'pihak_kedua_alamat',
                'pihak_kedua_telepon', 'pihak_kedua_bank', 'pihak_kedua_no_rekening',
            ]);
        });
    }
};
