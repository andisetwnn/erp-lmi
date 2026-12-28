<?php

namespace App\Support;

use App\Models\NotifikasiPerangkat;
use App\Models\PanduanBaca;
use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Activity;

/**
 * Mode lihat saja (28 Des 2026) — untuk peran Advisor: bisa membuka hampir semua halaman,
 * tetapi tidak bisa menambah, mengubah, menghapus, atau mengunggah apa pun.
 *
 * Aktif bagi pemegang izin `lihat.semua` selain Super Admin. Dipakai untuk menyembunyikan
 * tombol aksi, dan sebagai penjaga pusat: penyimpanan data dan unggahan ditolak di satu
 * tempat, jadi tombol yang terlewat disembunyikan pun tetap tidak bisa mengubah data.
 */
final class ModeLihat
{
    public const PESAN = 'Akun ini hanya untuk melihat — tidak bisa menambah, mengubah, menghapus, atau mengunggah.';

    /** Catatan yang tetap boleh tertulis karena bukan data usaha: jejak aktivitas, jejak baca panduan, HP notifikasi. */
    private const MODEL_BOLEH = [Activity::class, PanduanBaca::class, NotifikasiPerangkat::class];

    /** Kolom akun sendiri yang diperbarui sistem saat masuk/keluar atau memilih proyek. */
    private const KOLOM_AKUN_BOLEH = ['remember_token', 'password', 'proyek_terakhir_id', 'updated_at'];

    public static function aktif(?Authenticatable $pengguna = null): bool
    {
        $pengguna ??= auth('web')->user();

        return $pengguna instanceof User
            && $pengguna->can('lihat.semua')
            && ! $pengguna->hasRole('super-admin');
    }

    /** Apakah penyimpanan/penghapusan model ini tetap diizinkan saat mode lihat aktif. */
    public static function bolehDitulis(Model $model): bool
    {
        if (in_array($model::class, self::MODEL_BOLEH, true)) {
            return true;
        }

        return $model instanceof User
            && $model->exists
            && $model->is(auth('web')->user())
            && array_diff(array_keys($model->getDirty()), self::KOLOM_AKUN_BOLEH) === [];
    }
}
