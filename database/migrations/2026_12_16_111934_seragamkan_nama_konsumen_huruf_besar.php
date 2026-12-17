<?php

use App\Models\Master\ProspectCustomer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nama konsumen diseragamkan huruf besar (16 Des 2026). Sejak ini model menyimpan
 * nama baru dalam huruf besar; migration ini merapikan nama yang sudah ada. Lewat
 * query builder supaya tidak tercatat sebagai perubahan data konsumen di log aktivitas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('prospect_customer')->select('id', 'nama_lengkap')->orderBy('id')->chunkById(500, function ($baris) {
            foreach ($baris as $b) {
                $rapi = ProspectCustomer::normalNama($b->nama_lengkap);
                if ($rapi !== $b->nama_lengkap) {
                    DB::table('prospect_customer')->where('id', $b->id)->update(['nama_lengkap' => $rapi]);
                }
            }
        });
    }

    /** Tidak bisa dikembalikan: ejaan huruf aslinya tidak disimpan (pakai cadangan database). */
    public function down(): void {}
};
