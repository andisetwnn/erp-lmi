<?php

namespace App\Services;

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use Illuminate\Support\Facades\Storage;

/**
 * Siteplan penjualan (17 Des 2026): tiap kavling yang sudah dipetakan lewat
 * Master Proyek › Mapping Siteplan, diwarnai menurut keadaan penjualannya.
 *
 * Pemetaannya sama dengan siteplan Booking di DBOS; bedanya pembaca — halaman ini
 * untuk melihat mana yang sudah terjual, bukan untuk memilih unit.
 */
class SiteplanService
{
    /** Urutan dan nama kategori, sama dengan keterangan warna di halaman. */
    public const KATEGORI = [
        'tersedia' => 'Tersedia',
        'terjual' => 'Terjual, belum akad',
        'akad' => 'Sudah akad',
        'draft' => 'Belum dirilis',
    ];

    /** Tahap Laporan Matrix dalam bahasa sehari-hari. */
    private const TAHAP = [
        'SUDAH AKAD' => 'Sudah akad',
        'TERBIT SP3K' => 'SP3K terbit',
        'PROSES BANK' => 'Proses bank',
        'BL BELUM WAWANCARA' => 'Berkas lengkap, belum wawancara',
        'BERKAS BELUM LENGKAP' => 'Berkas belum lengkap',
        'CASH' => 'Tunai',
    ];

    public function __construct(private MatrixSistemService $matrix) {}

    /**
     * Ukuran gambar siteplan dalam piksel, atau null bila berkasnya tidak ada.
     *
     * @return array{0: int, 1: int}|null
     */
    public function ukuranGambar(Proyek $proyek): ?array
    {
        if (! $proyek->siteplan || ! Storage::disk('public')->exists($proyek->siteplan)) {
            return null;
        }

        $ukuran = @getimagesize(Storage::disk('public')->path($proyek->siteplan));

        return $ukuran ? [(int) $ukuran[0], (int) $ukuran[1]] : null;
    }

    /**
     * Semua unit proyek. Unit yang sudah dipetakan membawa titik poligonnya dalam
     * piksel gambar; yang belum, `titik` bernilai null.
     *
     * @return list<array{id: int, kode: string, blok: string, nomor: int, kategori: string, tahap: ?string, konsumen: ?string, sales: ?string, tanggal_spr: ?string, tanggal_akad: ?string, bayar: ?string, harga: float, tipe: ?string, progres: ?string, progres_angka: ?float, lot: ?int, spr_id: ?int, titik: ?string, label_x: ?float, label_y: ?float, label_besar: ?float, sisi: ?float}>
     */
    public function unit(int $proyekId, int $lebar, int $tinggi): array
    {
        return Rumah::with([
            'tipeRumah:id,nama_tipe,luas_bangunan,luas_tanah,harga_jual',
            'sprAktif',
            'sprAktif.prospectCustomer:id,nama_lengkap',
            'sprAktif.sales:id,nama',
            'sprAktif.pemberkasan',
        ])
            ->where('proyek_id', $proyekId)
            ->get()
            ->sortBy(fn (Rumah $r) => [$r->blok, (int) $r->nomor_unit])
            ->map(fn (Rumah $r) => $this->baris($r, $lebar, $tinggi))
            ->values()
            ->all();
    }

    public function kategori(Rumah $r): string
    {
        $spr = $r->sprAktif;

        return match (true) {
            $spr?->status === 'akad' => 'akad',
            $spr !== null, in_array($r->status, ['booking', 'terjual'], true) => 'terjual',
            $r->status === 'draft' => 'draft',
            default => 'tersedia',
        };
    }

    /** @return array<string, mixed> */
    private function baris(Rumah $r, int $lebar, int $tinggi): array
    {
        $spr = $r->sprAktif;
        $tipe = $r->tipeRumah;
        $bentuk = $this->bentuk($r, $lebar, $tinggi);

        $bayar = match (true) {
            $spr === null => null,
            $spr->jenis_pembayaran === 'kpr' => trim('KPR '.($spr->pemberkasan?->bank_kode ?? '')),
            $spr->jenis_pembayaran === 'cash_bertahap' => 'Tunai bertahap',
            default => 'Tunai',
        };

        return [
            'id' => $r->id,
            'kode' => $r->kode_unit,
            'blok' => (string) $r->blok,
            'nomor' => (int) $r->nomor_unit,
            'kategori' => $this->kategori($r),
            'tahap' => match (true) {
                $spr !== null => self::TAHAP[$this->matrix->seksi($spr)] ?? null,
                $r->status === 'booking' => 'Booking',
                default => null,
            },
            'konsumen' => $spr?->prospectCustomer?->nama_lengkap,
            'sales' => $spr?->sales?->nama,
            'tanggal_spr' => $spr?->tanggal_spr?->translatedFormat('d M Y'),
            'tanggal_akad' => $spr?->status === 'akad' ? $spr->tgl_akad?->translatedFormat('d M Y') : null,
            'bayar' => $bayar,
            'harga' => (float) ($spr?->total_harga ?: $r->harga_jual),
            'tipe' => $tipe ? trim(($tipe->nama_tipe ?? '').($tipe->luas_bangunan
                ? ' · LB '.Rumah::teksPersen($tipe->luas_bangunan).' / LT '.Rumah::teksPersen($tipe->luas_tanah)
                : '')) : null,
            'progres' => $r->progres_fisik !== null ? $r->progres_teks : null,
            'progres_angka' => $r->progres_fisik !== null ? (float) $r->progres_fisik : null,
            'lot' => $r->lot,
            'spr_id' => $spr?->id,
            ...$bentuk,
        ];
    }

    /**
     * Poligon unit dalam piksel gambar, beserta letak dan besar nomor unitnya.
     * Pemetaan lama berupa kotak (x, y, lebar, tinggi dalam persen) diubah jadi empat titik.
     *
     * @return array{titik: ?string, label_x: ?float, label_y: ?float, label_besar: ?float, sisi: ?float}
     */
    private function bentuk(Rumah $r, int $lebar, int $tinggi): array
    {
        $persen = match (true) {
            is_array($r->siteplan_points) && count($r->siteplan_points) >= 3 => $r->siteplan_points,
            $r->siteplan_x !== null && $r->siteplan_w !== null => [
                [$r->siteplan_x, $r->siteplan_y],
                [$r->siteplan_x + $r->siteplan_w, $r->siteplan_y],
                [$r->siteplan_x + $r->siteplan_w, $r->siteplan_y + $r->siteplan_h],
                [$r->siteplan_x, $r->siteplan_y + $r->siteplan_h],
            ],
            default => null,
        };

        if ($persen === null) {
            return ['titik' => null, 'label_x' => null, 'label_y' => null, 'label_besar' => null, 'sisi' => null];
        }

        $titik = array_map(fn ($p) => [(float) $p[0] / 100 * $lebar, (float) $p[1] / 100 * $tinggi], $persen);
        $xs = array_column($titik, 0);
        $ys = array_column($titik, 1);
        [$cx, $cy] = $this->titikTengah($titik);
        $sisi = min(max($xs) - min($xs), max($ys) - min($ys));

        return [
            'titik' => implode(' ', array_map(fn ($p) => round($p[0], 1).','.round($p[1], 1), $titik)),
            'label_x' => round($cx, 1),
            'label_y' => round($cy, 1),
            'label_besar' => round(max(10, min(40, $sisi * 0.42)), 1),
            'sisi' => round($sisi, 1),
        ];
    }

    /**
     * Kotak pembatas sekumpulan unit yang sudah dipetakan — [x0, y0, x1, y1] dalam
     * piksel gambar — untuk bingkai awal peta dan perbesaran ke satu blok.
     *
     * @param  iterable<array{titik: ?string}>  $unit
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public static function kotak(iterable $unit): ?array
    {
        $xs = $ys = [];

        foreach ($unit as $u) {
            foreach (explode(' ', (string) $u['titik']) as $p) {
                if (str_contains($p, ',')) {
                    [$x, $y] = explode(',', $p);
                    $xs[] = (float) $x;
                    $ys[] = (float) $y;
                }
            }
        }

        return $xs ? [min($xs), min($ys), max($xs), max($ys)] : null;
    }

    /**
     * Titik berat poligon (rumus shoelace) — poligon hasil deteksi otomatis bisa
     * bertakik di dekat lingkaran nama blok, dan tengah kotak pembatasnya bisa
     * jatuh di luar kavling.
     *
     * @param  list<array{0: float, 1: float}>  $titik
     * @return array{0: float, 1: float}
     */
    private function titikTengah(array $titik): array
    {
        $luas = $cx = $cy = 0.0;
        $n = count($titik);

        for ($i = 0; $i < $n; $i++) {
            [$x0, $y0] = $titik[$i];
            [$x1, $y1] = $titik[($i + 1) % $n];
            $silang = $x0 * $y1 - $x1 * $y0;
            $luas += $silang;
            $cx += ($x0 + $x1) * $silang;
            $cy += ($y0 + $y1) * $silang;
        }

        if (abs($luas) < 1e-6) {
            return [array_sum(array_column($titik, 0)) / $n, array_sum(array_column($titik, 1)) / $n];
        }

        return [$cx / (3 * $luas), $cy / (3 * $luas)];
    }
}
