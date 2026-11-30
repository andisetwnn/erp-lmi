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
 * (bawaan kemarin). Tabel ditulis menurun per bulan karena dibaca di HP.
 */
class LaporanHarianService
{
    private const NAMA_BULAN = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    public function __construct(private RingkasanDireksiService $ringkasan) {}

    /**
     * Susun laporan untuk satu tanggal. Biasanya satu pesan; dipecah per proyek
     * bila melebihi batas panjang pesan Telegram.
     *
     * @return list<string> pesan berformat HTML Telegram
     */
    public function susun(CarbonImmutable $tanggal): array
    {
        $tanggal = $tanggal->locale('id');
        $tahun = $tanggal->year;
        $persediaan = $this->ringkasan->persediaan($tahun);
        $marketing = $this->ringkasan->marketing($tahun, $tanggal);
        $harian = $this->harian($tanggal);

        $kepala = '📊 <b>Laporan Harian</b> · '.$tanggal->translatedFormat('l, d M Y');

        $blok = [];
        foreach ($persediaan['proyekList'] as $p) {
            $total = (int) ($persediaan['totalKavling'][$p->id] ?? 0);
            $adaMarketing = ($marketing['penjualanTarget'][$p->id] ?? 0) + ($marketing['akadTarget'][$p->id] ?? 0)
                + ($marketing['penjualanReal'][$p->id] ?? 0) + ($marketing['akadReal'][$p->id] ?? 0) > 0;

            if ($total === 0 && ! $adaMarketing) {
                continue;
            }

            $blok[] = $this->blokProyek($p, $tanggal, $persediaan, $marketing, $harian);
        }

        if ($blok === []) {
            return [$kepala."\n\nBelum ada data proyek."];
        }

        $satu = $kepala."\n".implode("\n\n", $blok);

        if (mb_strlen($satu) <= TelegramService::BATAS_PESAN) {
            return [$satu];
        }

        return array_map(fn (string $b) => $kepala."\n".$b, $blok);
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

    private function blokProyek($p, CarbonImmutable $tanggal, array $persediaan, array $marketing, array $harian): string
    {
        $nilai = fn (string $kunci) => (int) (collect($persediaan['metrics'])->firstWhere('key', $kunci)['values'][$p->id] ?? 0);

        $total = $nilai('total_kavling');
        $akad = $nilai('akad');
        $dibangun = $nilai('sudah_dibangun');
        $belum = $nilai('belum_dibangun');
        $aktif = $nilai('konsumen_aktif');
        $nonLot = $nilai('konsumen_non_lot');

        $baris = [
            $this->barisAngka('Total kavling', $total),
            $this->barisAngka('Akad', $akad, $total > 0 ? '('.round($akad / $total * 100).'%)' : ''),
            $this->barisAngka('Dibangun, blm akad', $dibangun, "{$aktif} terjual · ".($dibangun - $aktif).' blm'),
            $this->barisAngka('Belum dibangun', $belum, "{$nonLot} terjual · ".($belum - $nonLot).' blm'),
            $this->barisAngka('Konsumen aktif', $aktif),
            $this->barisAngka('Konsumen non LOT', $nonLot),
            $this->barisAngka('Stok berjalan', $nilai('stok_berjalan')),
        ];

        return implode("\n", [
            '<b>'.e($p->nama_proyek).'</b>',
            '',
            '<b>'.$this->labelHari($tanggal).'</b>   Penjualan <b>'.($harian['penjualan'][$p->id] ?? 0)
                .'</b> · Akad <b>'.($harian['akad'][$p->id] ?? 0).'</b>',
            '',
            '🏠 <b>PERSEDIAAN RUMAH</b>',
            '<pre>'.e(implode("\n", $baris)).'</pre>',
            '',
            $this->tabelTarget('📈', 'PENJUALAN', $tanggal->year, $marketing['penjualanTargetBulan'][$p->id] ?? [], $marketing['penjualanRealBulan'][$p->id] ?? []),
            '',
            $this->tabelTarget('🔑', 'AKAD', $tanggal->year, $marketing['akadTargetBulan'][$p->id] ?? [], $marketing['akadRealBulan'][$p->id] ?? []),
        ]);
    }

    private function barisAngka(string $label, int $angka, string $catatan = ''): string
    {
        return rtrim(str_pad($label, 19).str_pad((string) $angka, 5, ' ', STR_PAD_LEFT).($catatan !== '' ? '  '.$catatan : ''));
    }

    /**
     * Target vs realisasi setahun, sama dengan Dashboard Direksi: ringkasan
     * terhadap target setahun, lalu per bulan dari bulan pertama yang berisi
     * angka sampai Desember.
     *
     * @param  array<int, int>  $target
     * @param  array<int, int>  $real
     */
    private function tabelTarget(string $ikon, string $judul, int $tahun, array $target, array $real): string
    {
        $t = fn (int $b) => (int) ($target[$b] ?? 0);
        $r = fn (int $b) => (int) ($real[$b] ?? 0);

        $jumlahTarget = array_sum(array_map($t, range(1, 12)));
        $jumlahReal = array_sum(array_map($r, range(1, 12)));

        $ringkas = "{$jumlahReal}/{$jumlahTarget}"
            .($jumlahTarget > 0 ? ' ('.round($jumlahReal / $jumlahTarget * 100).'%)' : '')
            .' · '.$this->selisih($jumlahReal - $jumlahTarget);

        $mulai = collect(range(1, 12))->first(fn ($b) => $t($b) !== 0 || $r($b) !== 0);

        if ($mulai === null) {
            return "{$ikon} <b>{$judul} {$tahun}</b>\n<i>Belum ada target maupun realisasi.</i>";
        }

        $baris = ['Bln  Target  Real   +/-'];
        for ($b = $mulai; $b <= 12; $b++) {
            $baris[] = self::NAMA_BULAN[$b].' '.str_pad((string) $t($b), 7, ' ', STR_PAD_LEFT)
                .str_pad((string) $r($b), 6, ' ', STR_PAD_LEFT)
                .mb_str_pad($this->selisih($r($b) - $t($b)), 6, ' ', STR_PAD_LEFT);
        }

        return "{$ikon} <b>{$judul} {$tahun}</b> · {$ringkas}\n<pre>".e(implode("\n", $baris)).'</pre>';
    }

    /** Selisih bertanda, dengan tanda minus tipografis seperti di dashboard. */
    private function selisih(int $n): string
    {
        return $n > 0 ? '+'.$n : ($n < 0 ? '−'.abs($n) : '0');
    }
}
