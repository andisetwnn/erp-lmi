<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Akun yang dinonaktifkan langsung keluar di permintaan berikutnya (audit keamanan S2,
 * 27 Des 2026). Dulu nonaktif hanya menolak login baru; sesi yang sedang berjalan tetap
 * bisa dipakai sampai pemiliknya keluar sendiri.
 */
class PastikanAkunAktif
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach (['web' => 'login', 'sales' => 'dbos.login'] as $guard => $halamanMasuk) {
            $akun = Auth::guard($guard)->user();

            // Hanya yang jelas dinonaktifkan; nilai kosong tidak dianggap nonaktif.
            if (! $akun || $akun->is_aktif !== false) {
                continue;
            }

            Auth::guard($guard)->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // Permintaan Livewire: 419 membuat halaman menawarkan muat ulang, lalu diarahkan ke login.
            if ($request->hasHeader('X-Livewire')) {
                abort(419);
            }

            return redirect()->route($halamanMasuk)->withErrors([
                $guard === 'sales' ? 'dbos_username' : 'username' => __('Akun Anda sudah dinonaktifkan. Hubungi admin.'),
            ]);
        }

        return $next($request);
    }
}
