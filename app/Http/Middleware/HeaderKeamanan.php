<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Header pengaman di setiap respons (audit keamanan S5, 27 Des 2026).
 *
 * Content-Security-Policy belum dipasang: Livewire, Alpine, dan Flux memakai skrip
 * sebaris, jadi perlu dirancang tersendiri supaya tidak merusak halaman.
 */
class HeaderKeamanan
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'microphone=(), payment=(), usb=()');

        // HSTS hanya lewat https di production: browser lalu menolak membuka versi http selama setahun.
        if ($request->isSecure() && app()->isProduction()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        // Versi PHP tidak perlu diumumkan.
        $response->headers->remove('X-Powered-By');
        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        return $response;
    }
}
