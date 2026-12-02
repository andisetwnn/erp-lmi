<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Luas bidang kedua disimpan apa adanya seperti di Excel legal — kadang dua
 * bidang sekaligus ("28+32") — supaya Excel unduhan Data Legal sama persis
 * dengan berkas tim legal. Angka lama dirapikan tanpa ",00".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sertifikat', function (Blueprint $table) {
            $table->string('luas_sertifikat_2', 40)->nullable()->change();
        });

        DB::table('sertifikat')->whereNotNull('luas_sertifikat_2')->get(['id', 'luas_sertifikat_2'])
            ->each(fn ($s) => DB::table('sertifikat')->where('id', $s->id)->update([
                'luas_sertifikat_2' => is_numeric($s->luas_sertifikat_2)
                    ? rtrim(rtrim(number_format((float) $s->luas_sertifikat_2, 2, '.', ''), '0'), '.')
                    : $s->luas_sertifikat_2,
            ]));
    }

    public function down(): void
    {
        DB::table('sertifikat')->whereNotNull('luas_sertifikat_2')->get(['id', 'luas_sertifikat_2'])
            ->each(fn ($s) => DB::table('sertifikat')->where('id', $s->id)->update([
                'luas_sertifikat_2' => array_sum(array_map('floatval', explode('+', (string) $s->luas_sertifikat_2))),
            ]));

        Schema::table('sertifikat', function (Blueprint $table) {
            $table->decimal('luas_sertifikat_2', 8, 2)->nullable()->change();
        });
    }
};
