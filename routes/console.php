<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tiap 10 menit: lepas unit dari booking yang sudah lewat tanggal_expired.
Schedule::command('bookings:expire')->everyTenMinutes();

// Tiap hari: batalkan PO yang lewat batas hari tanpa pembayaran (Pengaturan Pembelian; kosong = tidak aktif).
Schedule::command('pembelian:batalkan-po-gantung')->dailyAt('01:00');

// Tiap pagi: laporan harian marketing (data kemarin) ke grup Telegram. Diam selama bot belum diatur.
Schedule::command('laporan:harian')->dailyAt('07:00')
    ->when(fn () => filled(config('services.telegram.token')) && filled(config('services.telegram.laporan_chat_id')))
    ->withoutOverlapping();
