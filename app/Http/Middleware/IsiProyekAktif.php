<?php

namespace App\Http\Middleware;

use App\Support\ProyekAktif;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sesi pengguna ERP yang belum punya proyek aktif langsung diisi proyek bawaannya
 * (28 Des 2026): proyek terakhir yang dipilih, atau satu-satunya proyek. Dulu setiap
 * login ulang harus membuka sidebar dan memilih proyek lagi, padahal proyeknya cuma satu.
 */
class IsiProyekAktif
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && ! $request->session()->has(ProyekAktif::SESI) && Auth::guard('web')->check()) {
            $proyekId = ProyekAktif::bawaan(Auth::guard('web')->user());

            if ($proyekId) {
                $request->session()->put(ProyekAktif::SESI, $proyekId);
            }
        }

        return $next($request);
    }
}
