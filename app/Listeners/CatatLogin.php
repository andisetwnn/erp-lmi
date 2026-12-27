<?php

namespace App\Listeners;

use App\Models\Master\Sales;
use App\Models\User;
use App\Support\BusinessActivityLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Login ERP dan DBOS ke Monitoring › Login (audit keamanan R2, 27 Des 2026).
 * Didaftarkan otomatis lewat event discovery Laravel. Pencatatan tidak boleh
 * menggagalkan login, jadi kesalahannya hanya dilaporkan.
 */
class CatatLogin
{
    public function handleLogin(Login $event): void
    {
        // Masuk otomatis dari cookie "Ingat saya" bukan login baru.
        if (Auth::guard($event->guard)->viaRemember()) {
            return;
        }

        try {
            BusinessActivityLogger::loginBerhasil($event->user, $event->guard);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function handleFailed(Failed $event): void
    {
        try {
            $username = trim((string) ($event->credentials['dbos_username'] ?? $event->credentials['username'] ?? $event->credentials['email'] ?? ''));

            $pengguna = $event->user ?? match (true) {
                $username === '' => null,
                $event->guard === 'sales' => Sales::where('dbos_username', $username)->first(),
                default => User::where('username', $username)->orWhere('email', $username)->first(),
            };

            BusinessActivityLogger::loginGagal($pengguna, $username, $event->guard);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
