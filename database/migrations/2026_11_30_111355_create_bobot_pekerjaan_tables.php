<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bobot pekerjaan per tipe rumah — dasar progres & kurva-S SPK (meniru Opname Teknik Delta).
 *
 * Satu tipe rumah punya beberapa grup pekerjaan (I, II, III…), tiap grup berisi item
 * berbobot (% dari total 100) dengan jadwal minggu mulai + durasi. Item boleh punya
 * "pecahan" — langkah bernama dengan persen kumulatif (Galian 25 → Cor 100) — yang
 * menjadi checklist pengawas. Setiap simpan dicatat sebagai versi supaya perubahan
 * bobot bisa ditelusuri; SPK yang sudah terbit memakai salinannya sendiri.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tipe_rumah', function (Blueprint $table) {
            // Harga borongan standar ke subcon per unit — nilai bawaan item SPK.
            $table->decimal('harga_borongan', 15, 2)->default(0)->after('harga_jual');
        });

        Schema::create('bobot_pekerjaan_grup', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('tipe_rumah_id')->constrained('tipe_rumah')->cascadeOnDelete();
            $table->string('kode', 10)->nullable();   // romawi: I, II, III…
            $table->string('nama', 150);
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->timestamps();
        });

        Schema::create('bobot_pekerjaan_item', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('bobot_pekerjaan_grup_id')->constrained('bobot_pekerjaan_grup')->cascadeOnDelete();
            $table->string('nama', 200);
            $table->decimal('bobot', 8, 4)->default(0);          // % dari total 100
            $table->unsignedSmallInteger('minggu_ke')->default(1);
            $table->unsignedSmallInteger('durasi_minggu')->default(1);
            $table->json('pecahan')->nullable();                 // [{persen, nama}] kumulatif
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->timestamps();
        });

        Schema::create('bobot_pekerjaan_versi', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('tipe_rumah_id')->constrained('tipe_rumah')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('label', 100)->nullable();            // "Impor Time Schedule", "Edit manual"
            $table->decimal('total', 8, 2)->default(0);
            $table->json('isi');                                 // salinan grup + item saat itu
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bobot_pekerjaan_versi');
        Schema::dropIfExists('bobot_pekerjaan_item');
        Schema::dropIfExists('bobot_pekerjaan_grup');

        Schema::table('tipe_rumah', function (Blueprint $table) {
            $table->dropColumn('harga_borongan');
        });
    }
};
