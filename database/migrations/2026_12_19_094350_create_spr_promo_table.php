<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Satu SPR boleh lebih dari satu promo (19 Des 2026) — mis. booking fee MENYALA
 * ditambah diskon UM unit ready dari memo direksi.
 *
 * Tiap promo yang menempel di SPR dicatat satu baris di sini beserta potongannya.
 * Kolom promo_* di tabel spr tetap ada sebagai ringkasan (jumlah potongan semua
 * promonya, promo_penjualan_id = promo pertama), jadi hitungan yang sudah memakai
 * kolom itu — sisa UM, Diskon UM di dokumen, laporan — tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spr_promo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('spr_id')->constrained('spr')->cascadeOnDelete();
            $table->foreignId('promo_penjualan_id')->constrained('promo_penjualan')->cascadeOnDelete();
            $table->decimal('potongan_utj', 15, 2)->default(0);
            $table->decimal('potongan_um', 15, 2)->default(0);
            $table->boolean('syarat_terpenuhi')->nullable();
            // Terisi untuk promo yang dilampirkan susulan.
            $table->string('alasan', 255)->nullable();
            // Nama kunci ditulis sendiri: nama bawaannya (spr_promo_oleh_user_id_foreign) sudah
            // dipakai kolom spr.promo_oleh_user_id, dan MySQL menolak nama kunci kembar.
            $table->foreignId('oleh_user_id')->nullable()
                ->constrained('users', indexName: 'spr_promo_pemasang_foreign')->nullOnDelete();
            $table->timestamps();

            $table->unique(['spr_id', 'promo_penjualan_id']);
        });

        // Promo yang sudah menempel di SPR dipindahkan ke sini, satu baris per SPR.
        DB::table('spr')->whereNotNull('promo_penjualan_id')->orderBy('id')
            ->each(function ($s) {
                DB::table('spr_promo')->insert([
                    'spr_id' => $s->id,
                    'promo_penjualan_id' => $s->promo_penjualan_id,
                    'potongan_utj' => $s->promo_potongan_utj ?? 0,
                    'potongan_um' => $s->promo_potongan_um ?? 0,
                    'syarat_terpenuhi' => $s->promo_syarat_terpenuhi,
                    'alasan' => $s->promo_alasan,
                    'oleh_user_id' => $s->promo_oleh_user_id,
                    'created_at' => $s->promo_at ?? $s->created_at,
                    'updated_at' => $s->promo_at ?? $s->updated_at,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('spr_promo');
    }
};
