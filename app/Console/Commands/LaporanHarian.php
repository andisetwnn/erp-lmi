<?php

namespace App\Console\Commands;

use App\Services\LaporanHarianService;
use App\Services\TelegramService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

class LaporanHarian extends Command
{
    protected $signature = 'laporan:harian {--tanggal= : Tanggal data (Y-m-d); bawaan kemarin} {--lihat : Tampilkan pesannya saja, tidak dikirim}';

    protected $description = 'Kirim laporan harian marketing (persediaan, target vs realisasi penjualan & akad) ke grup Telegram';

    public function handle(LaporanHarianService $laporan, TelegramService $telegram): int
    {
        try {
            $tanggal = $this->option('tanggal')
                ? CarbonImmutable::createFromFormat('Y-m-d', $this->option('tanggal'))->startOfDay()
                : CarbonImmutable::yesterday();
        } catch (Throwable) {
            $this->error('Format --tanggal harus Y-m-d, mis. 2026-11-29.');

            return self::FAILURE;
        }

        $pesan = $laporan->susun($tanggal);

        if ($this->option('lihat')) {
            foreach ($pesan as $p) {
                $this->line($p);
                $this->newLine();
            }

            return self::SUCCESS;
        }

        $chatId = config('services.telegram.laporan_chat_id');

        if (! $telegram->siap() || blank($chatId)) {
            $this->error('Bot belum diatur: isi TELEGRAM_BOT_TOKEN dan TELEGRAM_LAPORAN_CHAT_ID di .env.');

            return self::FAILURE;
        }

        try {
            foreach ($pesan as $p) {
                $telegram->kirim((string) $chatId, $p);
            }
        } catch (Throwable $e) {
            report($e);
            $this->error('Gagal mengirim: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info('Laporan '.$tanggal->format('d/m/Y').' terkirim ('.count($pesan).' pesan).');

        return self::SUCCESS;
    }
}
