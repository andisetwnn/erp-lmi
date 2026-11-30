<?php

namespace App\Services;

use App\Models\Master\Spr;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Laporan harian marketing untuk grup Telegram: Persediaan Rumah dan target vs
 * realisasi penjualan & akad, sama dengan Dashboard Direksi.
 *
 * Dikirim pagi hari, jadi isinya data sampai akhir tanggal yang dilaporkan
 * (bawaan kemarin). Teks bertabel dikirim lebih dulu, disusul gambar ringkas
 * per proyek tanpa keterangan.
 */
class LaporanHarianService
{
    private const NAMA_BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public function __construct(
        private RingkasanDireksiService $ringkasan,
        private GambarLaporanHarian $gambar,
    ) {}

    /**
     * Angka laporan per proyek. Proyek tanpa kavling maupun target/realisasi dilewati.
     *
     * @return list<array<string, mixed>>
     */
    public function data(CarbonImmutable $tanggal): array
    {
        $tanggal = $tanggal->locale('id');
        $tahun = $tanggal->year;
        $persediaan = $this->ringkasan->persediaan($tahun);
        $marketing = $this->ringkasan->marketing($tahun, $tanggal);
        $harian = $this->harian($tanggal);

        $hasil = [];
        foreach ($persediaan['proyekList'] as $p) {
            $nilai = fn (string $kunci) => (int) (collect($persediaan['metrics'])->firstWhere('key', $kunci)['values'][$p->id] ?? 0);
            $deret = fn (string $kunci) => array_values(array_map('intval', $marketing[$kunci][$p->id] ?? array_fill(1, 12, 0)));

            $baris = [
                'proyek' => $p->nama_proyek,
                'tahun' => $tahun,
                'tanggal_teks' => $tanggal->translatedFormat('l, d M Y'),
                'label_hari' => $this->labelHari($tanggal),
                'harian' => ['penjualan' => $harian['penjualan'][$p->id] ?? 0, 'akad' => $harian['akad'][$p->id] ?? 0],
                'persediaan' => [
                    'total' => $nilai('total_kavling'), 'akad' => $nilai('akad'),
                    'dibangun' => $nilai('sudah_dibangun'), 'dibangun_terjual' => $nilai('konsumen_aktif'),
                    'belum' => $nilai('belum_dibangun'), 'belum_terjual' => $nilai('konsumen_non_lot'),
                    'aktif' => $nilai('konsumen_aktif'), 'non_lot' => $nilai('konsumen_non_lot'),
                    'stok' => $nilai('stok_berjalan'),
                ],
                'penjualan' => ['target' => $deret('penjualanTargetBulan'), 'real' => $deret('penjualanRealBulan')],
                'akad' => ['target' => $deret('akadTargetBulan'), 'real' => $deret('akadRealBulan')],
            ];

            $adaMarketing = array_sum($baris['penjualan']['target']) + array_sum($baris['penjualan']['real'])
                + array_sum($baris['akad']['target']) + array_sum($baris['akad']['real']) > 0;

            if ($baris['persediaan']['total'] > 0 || $adaMarketing) {
                $hasil[] = $baris;
            }
        }

        return $hasil;
    }

    /**
     * Teks bertabel. Biasanya satu pesan; dipecah per proyek bila melebihi batas
     * panjang pesan Telegram.
     *
     * @param  list<array<string, mixed>>|null  $data  hasil data(); dihitung ulang bila kosong
     * @return list<string> pesan berformat HTML Telegram
     */
    public function susun(CarbonImmutable $tanggal, ?array $data = null): array
    {
        $data ??= $this->data($tanggal);
        $kepala = '📊 <b>Laporan Harian</b> · '.$tanggal->locale('id')->translatedFormat('l, d M Y');

        if ($data === []) {
            return [$kepala."\n\nBelum ada data proyek."];
        }

        $blok = array_map(fn (array $d) => $this->blokTeks($d), $data);
        $satu = $kepala."\n".implode("\n\n", $blok);

        if (mb_strlen($satu) <= TelegramService::BATAS_PESAN) {
            return [$satu];
        }

        return array_map(fn (string $b) => $kepala."\n".$b, $blok);
    }

    /**
     * Gambar ringkas per proyek, dikirim sesudah teks tanpa keterangan.
     *
     * @param  list<array<string, mixed>>|null  $data
     * @return list<array{png: string}>
     */
    public function gambar(CarbonImmutable $tanggal, ?array $data = null): array
    {
        $data ??= $this->data($tanggal);

        return array_map(fn (array $d) => ['png' => $this->gambar->buat($d)], $data);
    }

    /**
     * Penjualan dan akad yang terjadi pada tanggal itu, per proyek.
     *
     * @return array{penjualan: array<int, int>, akad: array<int, int>}
     */
    private function harian(CarbonImmutable $tanggal): array
    {
        $hitung = fn ($q) => $q->join('rumah', 'rumah.id', '=', 'spr.rumah_id')
            ->groupBy('rumah.proyek_id')
            ->pluck(DB::raw('COUNT(*)'), 'rumah.proyek_id')
            ->map(fn ($n) => (int) $n)
            ->all();

        return [
            'penjualan' => $hitung(Spr::query()->where('spr.status', '!=', 'cancelled')->whereDate('spr.tanggal_spr', $tanggal->toDateString())),
            'akad' => $hitung(Spr::query()->where('spr.status', 'akad')->whereDate('spr.tgl_akad', $tanggal->toDateString())),
        ];
    }

    /** Laporan pagi berisi data kemarin, tapi bisa juga dijalankan manual untuk tanggal lain. */
    private function labelHari(CarbonImmutable $tanggal): string
    {
        return match (true) {
            $tanggal->isYesterday() => 'KEMARIN',
            $tanggal->isToday() => 'HARI INI',
            default => mb_strtoupper($tanggal->translatedFormat('d M')),
        };
    }

    private function blokTeks(array $d): string
    {
        $p = $d['persediaan'];

        $baris = [
            $this->barisAngka('Total kavling', $p['total']),
            $this->barisAngka('Akad', $p['akad'], $p['total'] > 0 ? '('.round($p['akad'] / $p['total'] * 100).'%)' : ''),
            $this->barisAngka('Dibangun, blm akad', $p['dibangun'], "{$p['dibangun_terjual']} terjual · ".($p['dibangun'] - $p['dibangun_terjual']).' blm'),
            $this->barisAngka('Belum dibangun', $p['belum'], "{$p['belum_terjual']} terjual · ".($p['belum'] - $p['belum_terjual']).' blm'),
            $this->barisAngka('Konsumen aktif', $p['aktif']),
            $this->barisAngka('Konsumen non LOT', $p['non_lot']),
            $this->barisAngka('Stok berjalan', $p['stok']),
        ];

        return implode("\n", [
            '<b>'.e($d['proyek']).'</b>',
            '',
            '<b>'.$d['label_hari'].'</b>   Penjualan <b>'.$d['harian']['penjualan'].'</b> · Akad <b>'.$d['harian']['akad'].'</b>',
            '',
            '🏠 <b>PERSEDIAAN RUMAH</b>',
            '<pre>'.e(implode("\n", $baris)).'</pre>',
            '',
            $this->tabelTarget('📈', 'PENJUALAN', $d['tahun'], $d['penjualan']),
            '',
            $this->tabelTarget('🔑', 'AKAD', $d['tahun'], $d['akad']),
        ]);
    }

    private function barisAngka(string $label, int $angka, string $catatan = ''): string
    {
        return rtrim(str_pad($label, 19).str_pad((string) $angka, 5, ' ', STR_PAD_LEFT).($catatan !== '' ? '  '.$catatan : ''));
    }

    /** @param  array{target: list<int>, real: list<int>}  $d */
    private function ringkasTarget(array $d): string
    {
        $t = array_sum($d['target']);
        $r = array_sum($d['real']);

        return "{$r}/{$t}".($t > 0 ? ' ('.round($r / $t * 100).'%)' : '').' · '.$this->selisih($r - $t);
    }

    /**
     * Target vs realisasi setahun, sama dengan Dashboard Direksi: ringkasan
     * terhadap target setahun, lalu per bulan dari bulan pertama yang berisi
     * angka sampai Desember.
     *
     * @param  array{target: list<int>, real: list<int>}  $d
     */
    private function tabelTarget(string $ikon, string $judul, int $tahun, array $d): string
    {
        $mulai = collect(range(0, 11))->first(fn ($i) => $d['target'][$i] !== 0 || $d['real'][$i] !== 0);

        if ($mulai === null) {
            return "{$ikon} <b>{$judul} {$tahun}</b>\n<i>Belum ada target maupun realisasi.</i>";
        }

        $baris = ['Bln  Target  Real   +/-'];
        for ($i = $mulai; $i < 12; $i++) {
            $baris[] = self::NAMA_BULAN[$i].' '.str_pad((string) $d['target'][$i], 7, ' ', STR_PAD_LEFT)
                .str_pad((string) $d['real'][$i], 6, ' ', STR_PAD_LEFT)
                .mb_str_pad($this->selisih($d['real'][$i] - $d['target'][$i]), 6, ' ', STR_PAD_LEFT);
        }

        return "{$ikon} <b>{$judul} {$tahun}</b> · {$this->ringkasTarget($d)}\n<pre>".e(implode("\n", $baris)).'</pre>';
    }

    /** Selisih bertanda, dengan tanda minus tipografis seperti di dashboard. */
    private function selisih(int $n): string
    {
        return $n > 0 ? '+'.$n : ($n < 0 ? '−'.abs($n) : '0');
    }
}
