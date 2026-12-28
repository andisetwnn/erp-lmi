<?php

namespace App\Support;

use App\Models\Master\Proyek;
use App\Models\User;

/**
 * Proyek aktif — satu sumber untuk seluruh halaman: pemilih proyek di bilah atas.
 *
 * Halaman yang datanya milik sebuah proyek wajib menunggu proyek dipilih dulu;
 * kalau kosong, ia menampilkan ajakan memilih, bukan data semua proyek.
 *
 * Link yang membawa `?proyek=` (bookmark, tautan dari halaman lain) tidak boleh
 * diam-diam menimpa tampilan sementara picker menunjukkan proyek lain — itu yang
 * membingungkan. Jadi proyek dari link justru mengganti pilihan picker, dan
 * sesudah itu keduanya selalu sama.
 *
 * Sejak 28 Des 2026 sesi yang masih kosong diisi otomatis ({@see bawaan()}):
 * proyek terakhir yang dipilih pengguna, atau satu-satunya proyek yang ada.
 */
class ProyekAktif
{
    public const SESI = 'active_proyek_id';

    /**
     * Proyek yang dipakai halaman saat dibuka.
     *
     * @param  int|null  $dariLink  nilai `?proyek=` di alamat, kalau ada
     */
    public static function sinkron(?int $dariLink = null): ?int
    {
        if ($dariLink && Proyek::whereKey($dariLink)->exists()) {
            session([self::SESI => $dariLink]);
            self::ingat($dariLink);

            return $dariLink;
        }

        $sesi = session(self::SESI);

        return $sesi ? (int) $sesi : null;
    }

    public static function id(): ?int
    {
        $sesi = session(self::SESI);

        return $sesi ? (int) $sesi : null;
    }

    /** Proyek untuk sesi yang belum memilih: terakhir dipilih pengguna, atau satu-satunya proyek. */
    public static function bawaan(?User $pengguna): ?int
    {
        if ($pengguna?->proyek_terakhir_id && Proyek::whereKey($pengguna->proyek_terakhir_id)->exists()) {
            return (int) $pengguna->proyek_terakhir_id;
        }

        $semua = Proyek::query()->limit(2)->pluck('id');

        return $semua->count() === 1 ? (int) $semua->first() : null;
    }

    /** Ingat pilihan pengguna ERP yang sedang masuk, supaya login berikutnya langsung memakai proyek ini. */
    public static function ingat(int $proyekId): void
    {
        $pengguna = auth('web')->user();

        if ($pengguna instanceof User && (int) $pengguna->proyek_terakhir_id !== $proyekId) {
            $pengguna->forceFill(['proyek_terakhir_id' => $proyekId])->saveQuietly();
        }
    }
}
