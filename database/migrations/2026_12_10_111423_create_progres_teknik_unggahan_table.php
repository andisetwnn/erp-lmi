<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat unggahan Excel progres Admin Teknik (10 Des 2026). Berkas ini menggantikan
 * Matrix sebagai sumber progres bangunan dan LOT di Data Rumah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('progres_teknik_unggahan', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('proyek_id')->constrained('proyek')->cascadeOnDelete();
            /** Tanggal keadaan progres di lapangan — dipilih pengunggah, bukan tanggal unggah. */
            $table->date('tanggal_progres');
            $table->string('nama_berkas');
            $table->string('path_berkas')->nullable();
            $table->unsignedSmallInteger('jumlah_unit')->default(0);
            $table->unsignedSmallInteger('jumlah_diperbarui')->default(0);
            /** Jumlah perubahan per jenis: progres naik/turun, LOT, subcon, SPK baru/berubah. */
            $table->json('ringkasan')->nullable();
            /** Unit yang dilewati beserta alasannya: ganda antar-sheet atau tidak ada di Data Rumah. */
            $table->json('dilewati')->nullable();
            $table->foreignId('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['proyek_id', 'tanggal_progres']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('progres_teknik_unggahan');
    }
};
