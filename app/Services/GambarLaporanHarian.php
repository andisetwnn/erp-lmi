<?php

namespace App\Services;

use GdImage;
use RuntimeException;

/**
 * Gambar PNG laporan harian untuk Telegram: kartu target setahun, grafik batang
 * target vs realisasi per bulan, dan komposisi Persediaan Rumah.
 *
 * Dibuat dengan GD di server sendiri — angka penjualan tidak dikirim ke layanan
 * grafik pihak luar. Digambar dua kali lebih besar lalu diperkecil supaya tepi
 * dan huruf halus. Font DejaVu ikut terpasang bersama DomPDF.
 */
class GambarLaporanHarian
{
    private const SKALA = 2;

    private const LEBAR = 1080;

    private const TINGGI = 2190;

    private const NAMA_BULAN = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

    private GdImage $im;

    /** @var array<string, int> */
    private array $c = [];

    private string $font;

    private string $fontTebal;

    /**
     * @param  array<string, mixed>  $laporan  satu proyek dari LaporanHarianService::data()
     * @return string isi berkas PNG
     */
    public function buat(array $laporan): string
    {
        if (! function_exists('imagettftext')) {
            throw new RuntimeException('Ekstensi GD dengan dukungan FreeType tidak tersedia.');
        }

        $this->font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');
        $this->fontTebal = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');

        if (! is_file($this->font) || ! is_file($this->fontTebal)) {
            throw new RuntimeException('Font DejaVu tidak ditemukan.');
        }

        $this->im = imagecreatetruecolor(self::LEBAR * self::SKALA, self::TINGGI * self::SKALA);
        imagealphablending($this->im, true);
        $this->siapkanWarna();
        imagefilledrectangle($this->im, 0, 0, self::LEBAR * self::SKALA, self::TINGGI * self::SKALA, $this->c['latar']);

        $this->kepala($laporan['proyek'], $laporan['tanggal_teks']);
        $this->kemarin($laporan['label_hari'], $laporan['harian']);
        $this->kartuTahunan($laporan['tahun'], $laporan['penjualan'], $laporan['akad']);
        $this->grafik(680, 'PENJUALAN PER BULAN', $laporan['penjualan'], 'biru', 'biruMuda');
        $this->grafik(1230, 'AKAD PER BULAN', $laporan['akad'], 'hijau', 'hijauMuda');
        $this->persediaan($laporan['persediaan']);
        $this->tulis('ERP LMI · data s.d. '.$laporan['tanggal_teks'], self::LEBAR / 2, self::TINGGI - 32, 14, 'samar', false, 'tengah');

        $akhir = imagecreatetruecolor(self::LEBAR, self::TINGGI);
        imagecopyresampled($akhir, $this->im, 0, 0, 0, 0, self::LEBAR, self::TINGGI, self::LEBAR * self::SKALA, self::TINGGI * self::SKALA);

        ob_start();
        imagepng($akhir, null, 6);

        return (string) ob_get_clean();
    }

    private function siapkanWarna(): void
    {
        $palet = [
            'latar' => '#f4f4f5', 'kartu' => '#ffffff', 'garis' => '#e4e4e7',
            'teks' => '#18181b', 'redup' => '#71717a', 'samar' => '#a1a1aa',
            'gelap' => '#18181b', 'putih' => '#ffffff',
            'biru' => '#2563eb', 'biruMuda' => '#cfe0fd',
            'hijau' => '#059669', 'hijauMuda' => '#b7ecd9',
            'oranye' => '#f97316', 'abu' => '#a1a1aa',
            'merah' => '#e11d48', 'naik' => '#059669',
        ];

        foreach ($palet as $nama => $hex) {
            $this->c[$nama] = imagecolorallocate($this->im, hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
        }
    }

    private function s(float $v): int
    {
        return (int) round($v * self::SKALA);
    }

    private function kotak(float $x, float $y, float $w, float $h, float $r, string $warna): void
    {
        [$x, $y, $w, $h, $r] = [$this->s($x), $this->s($y), $this->s($w), $this->s($h), $this->s($r)];
        $r = (int) min($r, $h / 2, $w / 2);
        $isi = $this->c[$warna];

        imagefilledrectangle($this->im, $x + $r, $y, $x + $w - $r, $y + $h, $isi);
        imagefilledrectangle($this->im, $x, $y + $r, $x + $w, $y + $h - $r, $isi);

        foreach ([[$x + $r, $y + $r], [$x + $w - $r, $y + $r], [$x + $r, $y + $h - $r], [$x + $w - $r, $y + $h - $r]] as [$cx, $cy]) {
            imagefilledellipse($this->im, $cx, $cy, $r * 2, $r * 2, $isi);
        }
    }

    private function kartu(float $x, float $y, float $w, float $h): void
    {
        $this->kotak($x - 1, $y - 1, $w + 2, $h + 2, 19, 'garis');
        $this->kotak($x, $y, $w, $h, 18, 'kartu');
    }

    /** @return float lebar teks dalam satuan 1x */
    private function tulis(string $teks, float $x, float $y, float $ukuran, string $warna, bool $tebal = false, string $rata = 'kiri'): float
    {
        $f = $tebal ? $this->fontTebal : $this->font;
        $b = imagettfbbox($ukuran * self::SKALA, 0, $f, $teks);
        $lebar = $b[2] - $b[0];
        $px = $this->s($x) - ($rata === 'kanan' ? $lebar : ($rata === 'tengah' ? (int) ($lebar / 2) : 0));
        imagettftext($this->im, $ukuran * self::SKALA, 0, $px, $this->s($y), $this->c[$warna], $f, $teks);

        return $lebar / self::SKALA;
    }

    private function garis(float $x1, float $y, float $x2): void
    {
        imagefilledrectangle($this->im, $this->s($x1), $this->s($y), $this->s($x2), $this->s($y) + self::SKALA, $this->c['garis']);
    }

    private static function selisih(int $n): string
    {
        return $n > 0 ? '+'.$n : ($n < 0 ? '−'.abs($n) : '0');
    }

    private function kepala(string $proyek, string $tanggal): void
    {
        $this->kotak(0, 0, self::LEBAR, 210, 0, 'gelap');
        $this->tulis('LAPORAN HARIAN MARKETING', 56, 78, 17, 'samar', true);
        $this->tulis($proyek, 56, 140, 40, 'putih', true);
        $this->tulis($tanggal, 56, 182, 20, 'samar');
    }

    /** @param  array{penjualan: int, akad: int}  $harian */
    private function kemarin(string $label, array $harian): void
    {
        $y = 240;
        $this->kartu(40, $y, self::LEBAR - 80, 110);
        $this->tulis($label, 76, $y + 66, 16, 'redup', true);
        $l = $this->tulis('Penjualan', 300, $y + 66, 20, 'redup');
        $this->tulis((string) $harian['penjualan'], 300 + $l + 16, $y + 70, 34, 'biru', true);
        $l = $this->tulis('Akad', 620, $y + 66, 20, 'redup');
        $this->tulis((string) $harian['akad'], 620 + $l + 16, $y + 70, 34, 'hijau', true);
    }

    /**
     * @param  array{target: list<int>, real: list<int>}  $penjualan
     * @param  array{target: list<int>, real: list<int>}  $akad
     */
    private function kartuTahunan(int $tahun, array $penjualan, array $akad): void
    {
        $y = 380;

        foreach ([['PENJUALAN '.$tahun, $penjualan, 'biru', 'biruMuda', 40], ['AKAD '.$tahun, $akad, 'hijau', 'hijauMuda', 560]] as [$judul, $d, $tua, $muda, $x]) {
            $t = array_sum($d['target']);
            $r = array_sum($d['real']);
            $persen = $t > 0 ? (int) round($r / $t * 100) : 0;

            $this->kartu($x, $y, 480, 270);
            $this->tulis($judul, $x + 36, $y + 54, 16, 'redup', true);
            $l = $this->tulis((string) $r, $x + 36, $y + 140, 60, 'teks', true);
            $this->tulis('/ '.$t, $x + 36 + $l + 14, $y + 140, 28, 'samar', true);

            if ($t > 0) {
                $this->tulis($persen.'%', $x + 444, $y + 140, 34, $tua, true, 'kanan');
            }

            $this->kotak($x + 36, $y + 172, 408, 18, 9, $muda);
            if ($persen > 0) {
                $this->kotak($x + 36, $y + 172, max(18, 408 * min(1, $persen / 100)), 18, 9, $tua);
            }

            $this->tulis($t > 0 ? 'Selisih '.self::selisih($r - $t).' dari target setahun' : 'Target setahun belum diisi',
                $x + 36, $y + 236, 17, $t > 0 && $r - $t >= 0 ? 'naik' : ($t > 0 ? 'merah' : 'redup'), true);
        }
    }

    /** @param  array{target: list<int>, real: list<int>}  $d */
    private function grafik(float $y, string $judul, array $d, string $tua, string $muda): void
    {
        $x = 40;
        $w = self::LEBAR - 80;
        $this->kartu($x, $y, $w, 520);
        $this->tulis($judul, $x + 36, $y + 54, 16, 'redup', true);
        $this->kotak($x + $w - 300, $y + 38, 22, 22, 6, $muda);
        $this->tulis('Target', $x + $w - 268, $y + 57, 16, 'redup');
        $this->kotak($x + $w - 160, $y + 38, 22, 22, 6, $tua);
        $this->tulis('Real', $x + $w - 128, $y + 57, 16, 'redup');

        $maks = (int) (ceil(max(1, max($d['target']), max($d['real'])) / 10) * 10);
        $atas = $y + 110;
        $bawah = $y + 400;
        $kiri = $x + 70;
        $kanan = $x + $w - 24;

        foreach ([0, 0.5, 1] as $p) {
            $gy = $bawah - ($bawah - $atas) * $p;
            $this->garis($kiri, $gy, $kanan);
            $this->tulis((string) (int) round($maks * $p), $kiri - 14, $gy + 7, 14, 'samar', false, 'kanan');
        }

        $kelompok = ($kanan - $kiri) / 12;
        $lb = $kelompok * 0.34;

        for ($i = 0; $i < 12; $i++) {
            $t = (int) $d['target'][$i];
            $r = (int) $d['real'][$i];
            $gx = $kiri + $kelompok * $i + $kelompok * 0.14;
            $ht = ($bawah - $atas) * $t / $maks;
            $hr = ($bawah - $atas) * $r / $maks;

            // Angka target abu-abu biasa, angka realisasi tebal berwarna — supaya tidak tertukar.
            if ($t > 0) {
                $this->kotak($gx, $bawah - $ht, $lb, max(6, $ht), 5, $muda);
                $this->tulis((string) $t, $gx + $lb / 2, $bawah - max(6, $ht) - 10, 12, 'redup', false, 'tengah');
            }

            if ($r > 0) {
                $this->kotak($gx + $lb + 4, $bawah - $hr, $lb, max(6, $hr), 5, $tua);
                $this->tulis((string) $r, $gx + $lb * 1.5 + 4, $bawah - $hr - 10, 13, $tua, true, 'tengah');
            }

            $tengah = $kiri + $kelompok * $i + $kelompok / 2;
            $this->tulis(self::NAMA_BULAN[$i], $tengah, $bawah + 38, 15, 'redup', false, 'tengah');

            if ($t > 0 || $r > 0) {
                $beda = $r - $t;
                $this->tulis(self::selisih($beda), $tengah, $bawah + 76, 15, $beda < 0 ? 'merah' : ($beda > 0 ? 'naik' : 'samar'), true, 'tengah');
            }
        }

        $this->tulis('+/-', $kiri - 14, $bawah + 76, 13, 'samar', false, 'kanan');
    }

    /** @param  array<string, int>  $p */
    private function persediaan(array $p): void
    {
        $y = 1780;
        $this->kartu(40, $y, self::LEBAR - 80, 340);
        $this->tulis('PERSEDIAAN RUMAH', 76, $y + 54, 16, 'redup', true);
        $this->tulis($p['total'].' kavling', self::LEBAR - 76, $y + 54, 18, 'teks', true, 'kanan');

        if ($p['total'] > 0) {
            $lebar = self::LEBAR - 152;
            $bx = 76;

            foreach ([['akad', 'hijau'], ['dibangun', 'oranye'], ['belum', 'abu']] as [$k, $warna]) {
                $bw = $lebar * $p[$k] / $p['total'];

                if ($bw >= 8) {
                    $this->kotak($bx, $y + 82, $bw - 4, 40, 8, $warna);
                }

                if ($bw >= 70) {
                    $this->tulis((string) $p[$k], $bx + 16, $y + 111, 17, 'putih', true);
                }

                $bx += $bw;
            }
        }

        $kolom = [
            [76, 'hijau', 'Akad', $p['akad'], ($p['total'] > 0 ? round($p['akad'] / $p['total'] * 100) : 0).'% dari kavling'],
            [400, 'oranye', 'Dibangun, blm akad', $p['dibangun'], $p['dibangun_terjual'].' terjual · '.($p['dibangun'] - $p['dibangun_terjual']).' belum'],
            [724, 'abu', 'Belum dibangun', $p['belum'], $p['belum_terjual'].' terjual · '.($p['belum'] - $p['belum_terjual']).' belum'],
        ];

        foreach ($kolom as [$kx, $warna, $label, $n, $ket]) {
            $this->kotak($kx, $y + 160, 16, 16, 4, $warna);
            $this->tulis($label, $kx + 26, $y + 175, 15, 'redup');
            $this->tulis((string) $n, $kx, $y + 222, 30, 'teks', true);
            $this->tulis($ket, $kx, $y + 252, 14, 'redup');
        }

        $this->garis(76, $y + 278, self::LEBAR - 76);
        $this->tulis('Konsumen aktif  '.$p['aktif'].'     Non LOT  '.$p['non_lot'].'     Stok berjalan  '.$p['stok'], 76, $y + 318, 17, 'teks', true);
    }
}
