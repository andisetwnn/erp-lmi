<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * % UM unggahan Matrix lama diambil mentah dari kolom T, yang di sebagian baris
 * diketik tetap (4%) dan untuk konsumen lebih bayar terbaca 1%. Disamakan dengan
 * cara baca baru: UM Masuk ÷ Total UM. Baris tanpa Total UM dibiarkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('matrix_unit')
            ->where('total_um', '>', 0)
            ->update(['persen_um' => DB::raw(
                'CASE WHEN COALESCE(akumulasi_um, 0) * 1.0 / total_um < 1000'
                .' THEN ROUND(COALESCE(akumulasi_um, 0) * 1.0 / total_um, 4) ELSE 999.9999 END'
            )]);
    }

    public function down(): void
    {
        // Angka lama dari kolom T tidak disimpan; unggah ulang berkasnya bila perlu.
    }
};
