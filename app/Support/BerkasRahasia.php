<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Berkas pribadi konsumen dan pegawai — KTP, tanda tangan, bukti transfer, SPR bertanda
 * tangan dan bermeterai (audit keamanan K2/T1, 27 Des 2026).
 *
 * Dulu disimpan di disk publik: siapa pun yang tahu alamatnya bisa mengunduh tanpa login,
 * dan sebagian KTP bernama NIK. Sekarang di disk privat dengan nama acak, dan hanya bisa
 * dibuka lewat alamat bertanda tangan yang kedaluwarsa — alamat itu hanya dibuat di halaman
 * yang sudah memeriksa hak aksesnya sendiri.
 */
final class BerkasRahasia
{
    public const DISK = 'private';

    /** Folder berkas rahasia. Logo dan siteplan tetap di disk publik. */
    public const FOLDER = [
        'prospect-ktp', 'customer-ktp', 'utj-bukti', 'spr-materai', 'spr-signed',
        'tanda-tangan', 'konsumen-ttd', 'ttd-direksi',
    ];

    /** Lama alamat berlaku. Halaman Livewire membuat alamat baru setiap kali digambar ulang. */
    private const MENIT_BERLAKU = 240;

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    public static function ada(?string $path): bool
    {
        return self::bolehDisajikan($path) && self::disk()->exists($path);
    }

    /** Alamat untuk <img>/<a> di halaman yang hak aksesnya sudah diperiksa. */
    public static function url(?string $path): ?string
    {
        if (! self::ada($path)) {
            return null;
        }

        // Relatif: tanda tangan tidak bergantung pada skema/host (pernah ada alamat bertanda tangan
        // yang ditolak di Hostinger karena itu). Diperiksa dengan middleware signed:relative.
        return URL::temporarySignedRoute('berkas.lihat', now()->addMinutes(self::MENIT_BERLAKU), ['path' => $path], absolute: false);
    }

    /**
     * Gambar kecil (tanda tangan) disematkan langsung: dipakai di dokumen yang juga dicetak
     * DomPDF, yang tidak mengambil gambar lewat URL.
     */
    public static function dataUri(?string $path): ?string
    {
        if (! self::ada($path)) {
            return null;
        }

        $mime = self::disk()->mimeType($path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode((string) self::disk()->get($path));
    }

    /** Jalur berkas di server, untuk DomPDF yang memakai jalur berkas. */
    public static function jalur(?string $path): ?string
    {
        return self::ada($path) ? self::disk()->path($path) : null;
    }

    public static function simpan(UploadedFile $berkas, string $folder): string
    {
        return FileOptimizer::storeOptimized($berkas, $folder, self::DISK);
    }

    public static function tulis(string $path, string $isi): void
    {
        self::disk()->put($path, $isi);
    }

    public static function hapus(?string $path): void
    {
        if (self::ada($path)) {
            self::disk()->delete($path);
        }
    }

    /** Hanya folder rahasia yang boleh disajikan rute berkas; mencegah membaca berkas privat lain. */
    public static function bolehDisajikan(?string $path): bool
    {
        if ($path === null || $path === '' || str_contains($path, '..') || str_starts_with($path, '/')) {
            return false;
        }

        return in_array(explode('/', $path)[0], self::FOLDER, true);
    }
}
