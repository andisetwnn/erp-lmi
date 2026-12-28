<?php

use App\Http\Middleware\EnsurePimpinan;
use App\Http\Middleware\EnsureSalesLapangan;
use App\Http\Middleware\HeaderKeamanan;
use App\Http\Middleware\IsiProyekAktif;
use App\Http\Middleware\PastikanAkunAktif;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Hanya proxy di jaringan internal yang dipercaya (audit keamanan S4, 27 Des 2026).
        // Dulu '*': siapa pun bisa mengirim X-Forwarded-For palsu dan mengaku dari alamat lain,
        // sehingga batas percobaan login per alamat bisa diakali. Hostinger: CDN tidak aktif.
        $middleware->trustProxies(at: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7']);

        $middleware->append(HeaderKeamanan::class);
        $middleware->web(append: [PastikanAkunAktif::class, IsiProyekAktif::class]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'pimpinan' => EnsurePimpinan::class,
            'sales.lapangan' => EnsureSalesLapangan::class,
        ]);

        // Redirect guest ke login page yang sesuai (admin vs DBOS)
        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('dbos*')) {
                return route('dbos.login');
            }

            return route('login');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
