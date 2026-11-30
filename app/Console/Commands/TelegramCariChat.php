<?php

namespace App\Console\Commands;

use App\Services\TelegramService;
use Illuminate\Console\Command;
use Throwable;

class TelegramCariChat extends Command
{
    protected $signature = 'telegram:cari-chat';

    protected $description = 'Tampilkan grup/obrolan yang baru mengirim pesan ke bot — untuk mengisi TELEGRAM_LAPORAN_CHAT_ID';

    public function handle(TelegramService $telegram): int
    {
        try {
            $obrolan = $telegram->obrolanTerbaru();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($obrolan === []) {
            $this->warn('Belum ada pesan yang sampai ke bot. Kirim "/start" di grup yang sudah berisi bot, lalu jalankan lagi.');

            return self::SUCCESS;
        }

        $this->table(['ID', 'Jenis', 'Nama'], array_map(fn ($o) => [$o['id'], $o['jenis'], $o['nama']], $obrolan));

        return self::SUCCESS;
    }
}
