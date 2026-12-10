<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Biaya Pinalti (10 Des 2026): biaya ganti nama pemesan dan biaya pindah kavling,
 * dicatat Admin Sales di detail SPR sebagai realisasi pembayaran supaya nomor
 * kuitansinya ikut seri kuitansi UM.
 *
 * MySQL: ALTER TABLE ... MODIFY COLUMN ... ENUM(...). SQLite menyimpan enum
 * sebagai teks tanpa batasan pada skema yang dipakai tes — dilewati, sama seperti
 * migration refund_pindah.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE spr_realisasi_pembayaran MODIFY COLUMN jenis ENUM('bf','um','sbum','kpr','refund_pindah','ganti_nama','pindah_kavling') NOT NULL DEFAULT 'um'");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE spr_realisasi_pembayaran MODIFY COLUMN jenis ENUM('bf','um','sbum','kpr','refund_pindah') NOT NULL DEFAULT 'um'");
    }
};
