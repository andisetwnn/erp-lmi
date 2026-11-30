<?php

namespace App\Console\Commands;

use App\Services\LaporanHarianService;
use App\Services\TelegramService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

class LaporanHarian extends Command
{
    protected $signature = 'laporan:harian {--tanggal= : Tanggal data (Y-m-d); bawaan kemarin} {--lihat : Tampilkan teksnya dan simpan gambarnya saja, tidak dikirim}';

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

        $data = $laporan->data($tanggal);
        $teks = $laporan->susun($tanggal, $data);
        $gambar = $this->buatGambar($laporan, $tanggal, $data);

        if ($this->option('lihat')) {
            foreach ($gambar as $i => $g) {
                $path = storage_path('app/laporan-harian/'.$tanggal->format('Y-m-d').'-'.Str::slug($data[$i]['proyek']).'.png');
                @mkdir(dirname($path), 0775, true);
                file_put_contents($path, $g['png']);
                $this->info('Gambar: '.$path);
            }

            foreach ($teks as $t) {
                $this->line($t);
                $this->newLine();
            }

            return self::SUCCESS;
        }

        $chatId = config('services.telegram.laporan_chat_id');

        if (! $telegram->siap() || blank($chatId)) {
            $this->error('Bot belum diatur: isi TELEGRAM_BOT_TOKEN dan TELEGRAM_LAPORAN_CHAT_ID di .env.');

            return self::FAILURE;
        }

        // Teks lebih dulu (tampil di notifikasi), disusul gambar tanpa keterangan.
        // Gambar yang gagal tidak menggagalkan laporan — teksnya sudah lengkap.
        try {
            foreach ($teks as $t) {
                $telegram->kirim((string) $chatId, $t);
            }
        } catch (Throwable $e) {
            report($e);
            $this->error('Gagal mengirim: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($gambar as $i => $g) {
            try {
                $telegram->kirimFoto((string) $chatId, $g['png'], 'laporan-'.Str::slug($data[$i]['proyek']).'.png');
            } catch (Throwable $e) {
                report($e);
                $this->warn('Gambar tidak terkirim: '.$e->getMessage());
            }
        }

        $this->info('Laporan '.$tanggal->format('d/m/Y').' terkirim ('.count($gambar).' gambar, '.count($teks).' pesan).');

        return self::SUCCESS;
    }

    /** @return list<array{png: string}> kosong bila gambar gagal dibuat */
    private function buatGambar(LaporanHarianService $laporan, CarbonImmutable $tanggal, array $data): array
    {
        try {
            return $laporan->gambar($tanggal, $data);
        } catch (Throwable $e) {
            report($e);
            $this->warn('Gambar tidak dibuat: '.$e->getMessage());

            return [];
        }
    }
}
