<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SPK pembangunan (Modul Teknik).
 *
 * Penerbitan mengikuti alur DDM: permintaan (draft) → diajukan → disetujui = terbit,
 * atau ditolak. Saat terbit, bobot pekerjaan tipe disalin ke tiap unit
 * (spk_unit_tahapan) dan jadwal kurva-S dibangun (spk_jadwal) — sesudah itu perubahan
 * master bobot tidak lagi mengubah SPK ini (meniru Opname Teknik Delta).
 * Pembayaran/tagihan subcon dan verifikasi QA sengaja belum ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spk', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('proyek_id')->constrained('proyek')->cascadeOnDelete();
            $table->string('nomor', 60)->nullable()->unique();   // diberikan saat terbit
            $table->enum('jenis', ['rumah', 'infrastruktur'])->default('rumah');
            $table->string('judul', 200);
            $table->foreignId('subcon_id')->nullable()->constrained('subcon')->nullOnDelete();
            $table->date('tanggal_spk')->nullable();
            $table->date('tanggal_mulai')->nullable();
            $table->unsignedSmallInteger('durasi_minggu')->nullable();
            $table->date('target_selesai')->nullable();
            $table->decimal('nilai_kontrak', 15, 2)->default(0);
            $table->enum('status', ['draft', 'diajukan', 'ditolak', 'terbit', 'selesai', 'ditutup'])->default('draft');
            $table->json('ketentuan')->nullable();               // termin, denda, retensi — untuk cetakan
            $table->text('catatan')->nullable();
            $table->string('alasan_tolak', 500)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('diajukan_at')->nullable();
            $table->foreignId('diajukan_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('disetujui_at')->nullable();
            $table->foreignId('disetujui_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ditolak_at')->nullable();
            $table->foreignId('ditolak_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['proyek_id', 'status']);
        });

        Schema::create('spk_lot', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('spk_id')->constrained('spk')->cascadeOnDelete();
            $table->string('nama', 100);
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->timestamps();
        });

        Schema::create('spk_unit', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('spk_id')->constrained('spk')->cascadeOnDelete();
            $table->foreignId('spk_lot_id')->nullable()->constrained('spk_lot')->nullOnDelete();
            $table->foreignId('rumah_id')->constrained('rumah')->cascadeOnDelete();
            $table->foreignId('tipe_rumah_id')->nullable()->constrained('tipe_rumah')->nullOnDelete();
            $table->string('tipe_nama', 80)->nullable();          // salinan nama tipe
            $table->decimal('harga_borongan', 15, 2)->default(0);
            $table->json('tambahan')->nullable();                 // [{nama, nominal}] upah/pekerjaan tambahan
            $table->timestamps();

            $table->unique(['spk_id', 'rumah_id']);
        });

        Schema::create('spk_unit_tahapan', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('spk_unit_id')->constrained('spk_unit')->cascadeOnDelete();
            $table->string('kode_grup', 10)->nullable();
            $table->string('nama_grup', 150);
            $table->unsignedSmallInteger('urutan_grup')->default(0);
            $table->string('nama', 200);
            $table->decimal('bobot', 8, 4)->default(0);
            $table->unsignedSmallInteger('minggu_ke')->default(1);
            $table->unsignedSmallInteger('durasi_minggu')->default(1);
            $table->json('pecahan')->nullable();
            $table->unsignedSmallInteger('urutan')->default(0);
            $table->decimal('persen', 5, 2)->default(0);          // diisi pengawas (tahap berikutnya)
            $table->timestamps();
        });

        Schema::create('spk_jadwal', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('spk_id')->constrained('spk')->cascadeOnDelete();
            $table->unsignedSmallInteger('minggu_ke');
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai');
            $table->decimal('rencana_kumulatif', 8, 4)->default(0); // % kurva-S rencana
            $table->timestamps();

            $table->unique(['spk_id', 'minggu_ke']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spk_jadwal');
        Schema::dropIfExists('spk_unit_tahapan');
        Schema::dropIfExists('spk_unit');
        Schema::dropIfExists('spk_lot');
        Schema::dropIfExists('spk');
    }
};
