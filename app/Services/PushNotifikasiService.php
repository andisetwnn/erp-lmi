<?php

namespace App\Services;

use App\Models\Master\Perusahaan;
use App\Models\Master\Spr;
use App\Models\NotifikasiPerangkat;
use App\Models\User;
use App\Support\BusinessActivityLogger;
use App\Support\Notifikasi;
use Base64Url\Base64Url;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * Notifikasi ke HP (22 Des 2026) — kejadian yang masuk lonceng juga dikirim ke HP
 * penerimanya lewat Web Push, sehingga berbunyi walau ERP sedang ditutup.
 *
 * Kejadian dikumpulkan selama satu permintaan lalu dikirim sesudah jawabannya
 * sampai ke pengguna, jadi tidak memperlambat tombol yang ditekan. Beberapa
 * kejadian sekaligus untuk orang yang sama dijadikan satu notifikasi.
 */
class PushNotifikasiService
{
    /** Kunci VAPID — dibuat sekali, disimpan di storage (bukan .env). */
    private const BERKAS_KUNCI = 'notifikasi-vapid.json';

    /** Kejadian yang meminta tindakan penerimanya — didahulukan dan jadi judul notifikasi. */
    private const MINTA_TINDAKAN = ['spr.menunggu_pm'];

    /** @var list<int> */
    private array $antrian = [];

    public function __construct(private PengirimWebPush $pengirim) {}

    /** @return array{publicKey: string, privateKey: string} */
    public function kunci(): array
    {
        $jalur = Storage::disk('local')->path(self::BERKAS_KUNCI);

        if (! is_file($jalur)) {
            @mkdir(dirname($jalur), 0755, true);
            // Mode 'x' gagal bila berkas sudah ada: dua permintaan pertama yang
            // bersamaan tidak akan menulis dua pasang kunci yang berbeda.
            if ($h = @fopen($jalur, 'x')) {
                fwrite($h, (string) json_encode($this->buatKunci()));
                fclose($h);
            }
        }

        for ($i = 0; $i < 20; $i++) {
            $kunci = json_decode((string) @file_get_contents($jalur), true);
            if (isset($kunci['publicKey'], $kunci['privateKey'])) {
                return $kunci;
            }
            usleep(50_000);
        }

        throw new \RuntimeException('Kunci notifikasi tidak terbaca.');
    }

    public function kunciPublik(): string
    {
        return $this->kunci()['publicKey'];
    }

    /**
     * Sepasang kunci VAPID P-256, formatnya sama dengan VAPID::createVapidKeys(). Dibuat
     * sendiri supaya bisa menunjuk berkas konfigurasi OpenSSL bawaan PHP: di Windows
     * (komputer pengembang) tanpa itu OpenSSL gagal membuat kunci.
     *
     * @return array{publicKey: string, privateKey: string}
     */
    private function buatKunci(): array
    {
        $opsi = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $cnf = dirname(PHP_BINARY).'/extras/ssl/openssl.cnf';
        if (PHP_OS_FAMILY === 'Windows' && ! getenv('OPENSSL_CONF') && is_file($cnf)) {
            $opsi['config'] = $cnf;
        }

        $kunci = openssl_pkey_new($opsi);
        if (! $kunci) {
            throw new \RuntimeException('OpenSSL gagal membuat kunci notifikasi: '.openssl_error_string());
        }

        $ec = openssl_pkey_get_details($kunci)['ec'];
        $panjang = fn (string $biner) => str_pad($biner, 32, "\0", STR_PAD_LEFT);

        return [
            'publicKey' => Base64Url::encode("\x04".$panjang($ec['x']).$panjang($ec['y'])),
            'privateKey' => Base64Url::encode($panjang($ec['d'])),
        ];
    }

    /** Dipanggil tiap kali kejadian terekam. */
    public function catat(Activity $kejadian): void
    {
        if (! isset(BusinessActivityLogger::EVENT_LABELS[(string) $kejadian->event])) {
            return;
        }

        // Status unit yang berubah karena booking/SPR sudah terwakili kejadian
        // transaksinya — sama dengan saringan lonceng.
        if ($kejadian->event === 'unit.status_changed' && data_get($kejadian->properties, 'sumber') !== 'manual') {
            return;
        }

        // Impor dan perintah terjadwal bisa mencatat ratusan kejadian sekaligus.
        if (app()->runningInConsole() && ! app()->runningUnitTests()) {
            return;
        }

        if ($this->antrian === []) {
            app()->terminating(fn () => $this->kirimAntrian());
        }

        $this->antrian[] = $kejadian->id;
    }

    public function kirimAntrian(): void
    {
        [$id, $this->antrian] = [$this->antrian, []];

        if ($id === []) {
            return;
        }

        try {
            $this->kirimKejadian(Activity::with('subject')->whereIn('id', $id)->orderBy('id')->get());
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param  Collection<int, Activity>  $kejadian */
    public function kirimKejadian(Collection $kejadian): void
    {
        $setelan = Perusahaan::query()->first();

        if (($setelan && ! $setelan->notif_hp_aktif) || Notifikasi::sedangJamTenang($setelan)) {
            return;
        }

        $morphUser = (new User)->getMorphClass();
        $perUser = [];

        foreach ($kejadian as $k) {
            foreach (Notifikasi::penerima($k->event) as $userId) {
                // Yang melakukan tidak perlu diberi tahu tindakannya sendiri.
                if ($k->causer_type === $morphUser && (int) $k->causer_id === $userId) {
                    continue;
                }
                $perUser[$userId][] = $k;
            }
        }

        if ($perUser === []) {
            return;
        }

        $perangkat = NotifikasiPerangkat::with('user')->whereIn('user_id', array_keys($perUser))->get();

        if ($perangkat->isNotEmpty()) {
            $this->kirim($perangkat->map(fn (NotifikasiPerangkat $p) => [$p, $this->isi($perUser[$p->user_id], $p->user)]));
        }
    }

    /**
     * Uji kiriman dari menu lonceng atau halaman pengaturan — tetap dikirim walau
     * notifikasi HP dimatikan atau sedang jam tenang.
     *
     * @return array{ok: bool, pesan: string}
     */
    public function kirimPercobaan(NotifikasiPerangkat $perangkat): array
    {
        $hasil = $this->kirim(collect([[$perangkat, [
            'judul' => 'Notifikasi percobaan',
            'isi' => 'Notifikasi ERP LMI sudah masuk ke '.($perangkat->perangkat ?? 'perangkat ini').'.',
            'url' => route('dashboard', absolute: false),
            'tag' => 'percobaan',
        ]]]))[$perangkat->id] ?? ['ok' => false, 'alasan' => 'Tidak ada jawaban dari layanan notifikasi.'];

        return [
            'ok' => $hasil['ok'],
            'pesan' => $hasil['ok']
                ? 'Terkirim ke '.($perangkat->perangkat ?? 'perangkat').' — periksa HP-nya.'
                : 'Gagal: '.$hasil['alasan'],
        ];
    }

    /**
     * @param  Collection<int, array{0: NotifikasiPerangkat, 1: array<string, mixed>}>  $pesan
     * @return array<int, array{ok: bool, alasan: ?string}> menurut id perangkat
     */
    private function kirim(Collection $pesan): array
    {
        $menurutAlamat = [];
        $muatan = [];

        foreach ($pesan as [$perangkat, $isi]) {
            $menurutAlamat[$perangkat->endpoint] = $perangkat;
            $muatan[] = [
                'endpoint' => $perangkat->endpoint,
                'p256dh' => $perangkat->kunci_p256dh,
                'auth' => $perangkat->kunci_auth,
                'isi' => (string) json_encode($isi + ['waktu' => now()->getTimestampMs()]),
            ];
        }

        try {
            $laporan = $this->pengirim->kirim($this->kunci(), $this->subjek(), $muatan);
        } catch (Throwable $e) {
            report($e);
            $laporan = array_fill_keys(array_keys($menurutAlamat), ['ok' => false, 'kedaluwarsa' => false, 'alasan' => $e->getMessage()]);
        }

        $hasil = [];
        foreach ($menurutAlamat as $alamat => $perangkat) {
            $l = $laporan[$alamat] ?? ['ok' => false, 'kedaluwarsa' => false, 'alasan' => 'Tidak ada jawaban dari layanan notifikasi.'];

            if ($l['ok']) {
                $perangkat->update(['terakhir_terkirim_at' => now(), 'galat' => null]);
            } elseif ($l['kedaluwarsa']) {
                // Izin dicabut atau aplikasi dihapus dari HP — langganannya tidak berlaku lagi.
                $perangkat->delete();
                $l['alasan'] = 'Langganan di perangkat ini sudah tidak berlaku (izin dicabut atau aplikasi dihapus). Aktifkan ulang dari menu lonceng di perangkat itu.';
            } else {
                $perangkat->update(['terakhir_gagal_at' => now(), 'galat' => Str::limit((string) $l['alasan'], 250)]);
            }

            $hasil[$perangkat->id] = ['ok' => $l['ok'], 'alasan' => $l['alasan']];
        }

        return $hasil;
    }

    /**
     * @param  list<Activity>  $kejadian
     * @return array{judul: string, isi: string, url: string, tag: string}
     */
    private function isi(array $kejadian, User $user): array
    {
        $baris = fn (Activity $k) => BusinessActivityLogger::shortenDesc($k->description);
        // Kejadian yang meminta tindakan penerima (mis. persetujuan PM) didahulukan dan jadi judul,
        // supaya tidak tenggelam sebagai "2 kejadian baru".
        usort($kejadian, fn (Activity $a, Activity $b) => (int) in_array($b->event, self::MINTA_TINDAKAN, true) <=> (int) in_array($a->event, self::MINTA_TINDAKAN, true));
        $pertama = $kejadian[0];

        return [
            'judul' => count($kejadian) === 1 || in_array($pertama->event, self::MINTA_TINDAKAN, true)
                ? BusinessActivityLogger::labelFor($pertama->event)
                : count($kejadian).' kejadian baru',
            'isi' => count($kejadian) === 1
                ? $baris($pertama)
                : collect($kejadian)->map(fn (Activity $k) => BusinessActivityLogger::labelFor($k->event).' — '.$baris($k))->implode("\n"),
            'url' => $this->tautan($pertama, $user),
            'tag' => 'kejadian-'.$pertama->id,
        ];
    }

    /** Ketuk notifikasi → SPR-nya bila ada dan boleh dibuka, selain itu Monitoring atau Dashboard. */
    private function tautan(Activity $k, User $user): string
    {
        $sprId = match (true) {
            $k->subject instanceof Spr => $k->subject->id,
            isset($k->subject?->spr_id) => $k->subject->spr_id,
            default => null,
        };

        return match (true) {
            $sprId && $k->event === 'spr.menunggu_pm' && $user->can('spr.approve') => route('approval.spr.show', $sprId, absolute: false),
            $sprId && $user->can('spr.lihat') => route('marketing.spr.show', $sprId, absolute: false),
            $user->can('monitoring.lihat') => route('monitoring.index', absolute: false),
            default => route('dashboard', absolute: false),
        };
    }

    /** Kontak pengirim untuk layanan push: alamat ERP bila https. */
    private function subjek(): string
    {
        $alamat = (string) config('app.url');

        return str_starts_with($alamat, 'https://') ? $alamat : 'mailto:admin@lmi.test';
    }
}
