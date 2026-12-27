<?php

namespace App\Http\Controllers;

use App\Support\BerkasRahasia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menyajikan berkas rahasia (KTP, tanda tangan, bukti transfer, SPR bermeterai) lewat
 * alamat bertanda tangan yang kedaluwarsa — audit keamanan K2/T1, 27 Des 2026.
 * Hak akses diperiksa di halaman yang membuat alamatnya; rute ini hanya memeriksa
 * tanda tangan alamat dan bahwa berkasnya memang berada di folder rahasia.
 */
class BerkasRahasiaController extends Controller
{
    public function __invoke(string $path): Response
    {
        abort_unless(BerkasRahasia::ada($path), 404);

        return BerkasRahasia::disk()->response($path, null, [
            'Cache-Control' => 'private, max-age=3600',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
