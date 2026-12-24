<?php

use App\Support\BankPengirim;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bank pengirim konsumen di setiap realisasi (24 Des 2026). Di lapangan pembayaran
 * selalu lewat transfer, dan bank asalnya selama ini diketik di keterangan
 * ("BCA 02/12/26", "SEABANK ..."). Sekarang dipilih dari Master Bank.
 *
 * Bank digital dan dompet digital yang sering muncul ditambahkan ke Master Bank, lalu
 * realisasi lama diisi banknya dari kata pertama keterangan — hanya yang cocok persis.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['spr_realisasi_pembayaran', 'biaya_tambahan_realisasi'] as $tabel) {
            Schema::table($tabel, function (Blueprint $table) {
                $table->foreignId('bank_id')->nullable()->after('metode')->constrained('bank')->nullOnDelete();
            });
        }

        BankPengirim::lengkapiMaster();
        BankPengirim::isiDariKeterangan();
    }

    public function down(): void
    {
        foreach (['spr_realisasi_pembayaran', 'biaya_tambahan_realisasi'] as $tabel) {
            Schema::table($tabel, function (Blueprint $table) {
                $table->dropConstrainedForeignId('bank_id');
            });
        }
    }
};
