<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Kirim pesan lewat Bot API Telegram. Cukup HTTP biasa — tidak perlu paket tambahan.
 */
class TelegramService
{
    /** Batas panjang satu pesan Telegram. */
    public const BATAS_PESAN = 4096;

    public function siap(): bool
    {
        return filled(config('services.telegram.token'));
    }

    /** Kirim satu pesan berformat HTML Telegram (<b>, <i>, <pre>). */
    public function kirim(string $chatId, string $teks): void
    {
        $respons = $this->panggil('sendMessage', [
            'chat_id' => $chatId,
            'text' => $teks,
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ]);

        if (! ($respons['ok'] ?? false)) {
            throw new RuntimeException('Telegram menolak pesan: '.($respons['description'] ?? 'tanpa keterangan'));
        }
    }

    /** Kirim gambar PNG tanpa keterangan. */
    public function kirimFoto(string $chatId, string $png, string $namaBerkas = 'laporan.png'): void
    {
        $respons = Http::timeout(60)
            ->attach('photo', $png, $namaBerkas)
            ->post($this->alamat('sendPhoto'), ['chat_id' => $chatId])
            ->json() ?? [];

        if (! ($respons['ok'] ?? false)) {
            throw new RuntimeException('Telegram menolak gambar: '.($respons['description'] ?? 'tanpa keterangan'));
        }
    }

    /**
     * Obrolan yang baru-baru ini mengirim pesan ke bot — dipakai mencari id grup.
     *
     * @return list<array{id: string, jenis: string, nama: string}>
     */
    public function obrolanTerbaru(): array
    {
        $respons = $this->panggil('getUpdates', []);

        if (! ($respons['ok'] ?? false)) {
            throw new RuntimeException('Telegram menolak permintaan: '.($respons['description'] ?? 'tanpa keterangan'));
        }

        return collect($respons['result'] ?? [])
            ->map(fn (array $u) => $u['message']['chat'] ?? $u['my_chat_member']['chat'] ?? $u['channel_post']['chat'] ?? null)
            ->filter()
            ->unique('id')
            ->map(fn (array $c) => [
                'id' => (string) $c['id'],
                'jenis' => (string) ($c['type'] ?? ''),
                'nama' => (string) ($c['title'] ?? trim(($c['first_name'] ?? '').' '.($c['last_name'] ?? ''))),
            ])
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function panggil(string $metode, array $data): array
    {
        return Http::timeout(20)->asJson()
            ->post($this->alamat($metode), $data)
            ->json() ?? [];
    }

    private function alamat(string $metode): string
    {
        // Dirapikan: .env yang disunting lewat File Manager bisa membawa spasi atau tanda kutip.
        $token = trim((string) config('services.telegram.token'), " \t\r\n\"'");

        if (blank($token)) {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN belum diisi di .env.');
        }

        return "https://api.telegram.org/bot{$token}/{$metode}";
    }
}
