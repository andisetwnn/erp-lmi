<?php

use App\Support\Notifikasi;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengaturan Notifikasi (22 Des 2026): kejadian mana yang masuk ke lonceng dan HP
 * tiap peran kini diatur Super Admin, bukan tertanam di kode. Isi awalnya sama
 * dengan lonceng sebelumnya — izin monitoring.lihat menerima semua kejadian
 * penjualan, keuangan, dan unit; izin notifikasi.keuangan dua kejadian Keuangan.
 *
 * Ditambah daftar HP yang mengaktifkan notifikasi, serta saklar utama dan jam
 * tenang di data Perusahaan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifikasi_aturan', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('role_id')->constrained(config('permission.table_names.roles', 'roles'))->cascadeOnDelete();
            $table->string('event', 60);
            $table->timestamps();

            $table->unique(['role_id', 'event']);
        });

        Schema::create('notifikasi_perangkat', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('endpoint');
            // Alamat langganan bisa sangat panjang; keunikannya dijaga lewat sidik SHA-256.
            $table->char('endpoint_hash', 64)->unique();
            $table->string('kunci_p256dh');
            $table->string('kunci_auth');
            $table->string('perangkat', 80)->nullable();
            $table->timestamp('terakhir_terkirim_at')->nullable();
            $table->timestamp('terakhir_gagal_at')->nullable();
            $table->string('galat')->nullable();
            $table->timestamps();
        });

        Schema::table('perusahaan', function (Blueprint $table) {
            $table->boolean('notif_hp_aktif')->default(true)->after('batas_po_gantung_hari');
            $table->time('notif_jam_tenang_mulai')->nullable()->after('notif_hp_aktif');
            $table->time('notif_jam_tenang_selesai')->nullable()->after('notif_jam_tenang_mulai');
        });

        Notifikasi::isiAturanAwal();
    }

    public function down(): void
    {
        Schema::table('perusahaan', function (Blueprint $table) {
            $table->dropColumn(['notif_hp_aktif', 'notif_jam_tenang_mulai', 'notif_jam_tenang_selesai']);
        });
        Schema::dropIfExists('notifikasi_perangkat');
        Schema::dropIfExists('notifikasi_aturan');
    }
};
