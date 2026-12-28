<?php

namespace App\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Pengantar pesan ke layanan push peramban (Google, Apple, Mozilla). Dipisah dari
 * PushNotifikasiService supaya tes bisa menggantinya tanpa menghubungi internet.
 */
class PengirimWebPush
{
    /**
     * @param  array{publicKey: string, privateKey: string}  $kunci
     * @param  list<array{endpoint: string, p256dh: string, auth: string, isi: string}>  $pesan
     * @return array<string, array{ok: bool, kedaluwarsa: bool, alasan: ?string}> menurut endpoint
     */
    public function kirim(array $kunci, string $subjek, array $pesan): array
    {
        $pabrik = new HttpFactory;
        $webPush = new WebPush(
            ['VAPID' => ['subject' => $subjek, 'publicKey' => $kunci['publicKey'], 'privateKey' => $kunci['privateKey']]],
            // Urgensi tinggi: diantar segera walau HP sedang hemat daya. Lewat 4 jam
            // tanpa sinyal, kabarnya sudah basi — dibuang saja.
            ['TTL' => 4 * 3600, 'urgency' => 'high'],
            new Client(['timeout' => 15, 'connect_timeout' => 8]),
            $pabrik,
            $pabrik,
        );
        $webPush->setReuseVAPIDHeaders(true);

        foreach ($pesan as $p) {
            $webPush->queueNotification(
                new Subscription($p['endpoint'], $p['p256dh'], $p['auth'], ContentEncoding::aes128gcm),
                $p['isi'],
            );
        }

        $hasil = [];
        foreach ($webPush->flush() as $laporan) {
            $hasil[$laporan->getEndpoint()] = [
                'ok' => $laporan->isSuccess(),
                'kedaluwarsa' => $laporan->isSubscriptionExpired(),
                'alasan' => $laporan->isSuccess() ? null : $laporan->getReason(),
            ];
        }

        return $hasil;
    }
}
