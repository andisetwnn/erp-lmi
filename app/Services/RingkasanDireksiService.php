<?php

namespace App\Services;

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Spr;
use App\Models\Master\TargetMarketing;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Angka Persediaan Rumah dan Marketing Performance di Dashboard Direksi.
 *
 * Dipisah dari halamannya supaya laporan harian Telegram membaca hitungan yang
 * sama persis — angka di grup tidak boleh berbeda dengan yang tampil di layar.
 */
class RingkasanDireksiService
{
    /**
     * Penyaring unit untuk tiap kartu Persediaan Rumah. Dipakai untuk angka di kartu
     * sekaligus daftar rinciannya, supaya jumlah baris selalu sama dengan angkanya.
     *
     * - Tahap pembangunan mengikuti LOT (gelombang pembangunan): unit yang sudah turun
     *   LOT sedang/sudah dibangun. Progres fisik tidak dipakai karena belum diperbarui
     *   rutin oleh admin teknik. Akad, dibangun, dan belum dibangun membagi habis kavling.
     * - Stok kavling = total dikurangi akad, bukan unit berstatus "available": unit
     *   ditandai terjual begitu SPR disetujui, padahal menurut manajemen selama belum
     *   akad ia masih stok. Stok awal tahun hanya dikurangi akad sebelum tahun terpilih,
     *   menurut tanggal akad (bukan tanggal SPR) — SPR Desember yang akad Februari
     *   termasuk penjualan tahun berikutnya.
     */
    public function saringPersediaan(string $kunci, Builder $q, int $tahun): Builder
    {
        $akad = Spr::query()->select('rumah_id')->where('status', 'akad');
        $dibeli = Spr::query()->select('rumah_id')->whereIn('status', ['submitted', 'approved']);
        $akadSebelumTahunIni = Spr::query()->select('rumah_id')->where('status', 'akad')
            ->whereNotNull('tgl_akad')
            ->where('tgl_akad', '<', CarbonImmutable::create($tahun, 1, 1)->toDateString());

        return match ($kunci) {
            'akad' => $q->whereIn('id', $akad),
            'sudah_dibangun' => $q->whereNotNull('lot')->whereNotIn('id', $akad),
            'belum_dibangun' => $q->whereNull('lot')->whereNotIn('id', $akad),
            // Konsumen aktif = sudah membeli dan unitnya sudah dibangun (turun LOT); yang belum
            // turun LOT dihitung terpisah sebagai Konsumen Non LOT.
            'konsumen_aktif' => $q->whereIn('id', $dibeli)->whereNotIn('id', $akad)->whereNotNull('lot'),
            'konsumen_non_lot' => $q->whereIn('id', $dibeli)->whereNotIn('id', $akad)->whereNull('lot'),
            'stok_awal' => $q->whereNotIn('id', $akadSebelumTahunIni),
            'stok_berjalan' => $q->whereNotIn('id', $akad),
            default => $q,
        };
    }

    /**
     * Matrix Persediaan Rumah per proyek (state saat ini).
     *
     * @return array{proyekList: Collection, metrics: list<array<string, mixed>>, totalKavling: Collection, komposisi: Collection}
     */
    public function persediaan(int $tahun): array
    {
        $proyekList = Proyek::orderBy('nama_proyek')->get();
        $proyekIds = $proyekList->pluck('id');

        // Base counts per proyek
        $countByProyek = fn (?callable $filter = null) => Rumah::query()
            ->whereIn('proyek_id', $proyekIds)
            ->when($filter, fn ($q) => $filter($q))
            ->groupBy('proyek_id')
            ->pluck(DB::raw('COUNT(*)'), 'proyek_id');

        $totalKavling = $countByProyek();
        $rumahSelesai = $countByProyek(fn ($q) => $q->where('progres_fisik', 100));
        $rumahProses = $countByProyek(fn ($q) => $q->where('progres_fisik', '>', 0)->where('progres_fisik', '<', 100));

        $per = fn (string $kunci) => $countByProyek(fn ($q) => $this->saringPersediaan($kunci, $q, $tahun));
        $akadUnit = $per('akad');
        $sudahDibangun = $per('sudah_dibangun');
        $belumDibangun = $per('belum_dibangun');
        $konsumenAktif = $per('konsumen_aktif');
        $konsumenNonLot = $per('konsumen_non_lot');
        $stokAwal = $per('stok_awal');
        $stokBerjalan = $per('stok_berjalan');

        $komposisi = $proyekList->map(fn ($p) => [
            'nama' => $p->nama_proyek,
            'total' => (int) ($totalKavling[$p->id] ?? 0),
            'akad' => (int) ($akadUnit[$p->id] ?? 0),
            'dibangun' => (int) ($sudahDibangun[$p->id] ?? 0),
            'belum' => (int) ($belumDibangun[$p->id] ?? 0),
        ])->filter(fn ($k) => $k['total'] > 0)->values();

        $metrics = [
            [
                'key' => 'total_kavling', 'label' => 'Total Rencana Kavling', 'icon' => 'map', 'color' => 'sky', 'values' => $totalKavling,
                'info' => 'Seluruh unit yang terdaftar di master rumah, apa pun statusnya. Ini pembagi untuk persentase di baris lain.',
            ],
            [
                'key' => 'akad', 'label' => 'Akad', 'icon' => 'check-badge', 'color' => 'emerald', 'values' => $akadUnit, 'persen' => true,
                'info' => 'Unit yang SPR-nya sudah berstatus akad — serah terima selesai. Persentasenya terhadap Total Rencana Kavling.',
            ],
            [
                'key' => 'sudah_dibangun', 'label' => 'Sudah Dibangun, Belum Akad', 'icon' => 'wrench-screwdriver', 'color' => 'orange', 'values' => $sudahDibangun,
                'info' => 'Unit yang sudah turun LOT (masuk pembangunan) tapi belum akad, baik sudah ada pembelinya maupun belum.',
            ],
            [
                'key' => 'belum_dibangun', 'label' => 'Belum Dibangun', 'icon' => 'map-pin', 'color' => 'zinc', 'values' => $belumDibangun,
                'info' => 'Sisa kavling yang belum turun LOT dan belum akad, baik sudah ada pembelinya maupun belum.',
            ],
            [
                'key' => 'konsumen_aktif', 'label' => 'Konsumen Aktif', 'icon' => 'user-group', 'color' => 'amber', 'values' => $konsumenAktif,
                'info' => 'Konsumen yang sudah membeli — SPR-nya diajukan atau disetujui — dan unitnya sudah dibangun (sudah turun LOT), tapi belum akad.',
            ],
            [
                'key' => 'konsumen_non_lot', 'label' => 'Konsumen Non LOT', 'icon' => 'clock', 'color' => 'rose', 'values' => $konsumenNonLot,
                'info' => 'Konsumen yang sudah membeli tapi unitnya belum turun LOT — rumahnya belum mulai dibangun. Tidak termasuk Konsumen Aktif.',
            ],
            [
                'key' => 'stok_awal', 'label' => 'Stok Kavling Awal '.$tahun, 'icon' => 'calendar', 'color' => 'violet', 'values' => $stokAwal, 'persen' => true,
                'info' => 'Total kavling dikurangi akad tahun-tahun sebelum '.$tahun.'. Menunjukkan berapa banyak yang tersisa untuk dijual saat tahun itu dimulai.',
            ],
            [
                'key' => 'stok_berjalan', 'label' => 'Stok Kavling Berjalan', 'icon' => 'squares-2x2', 'color' => 'indigo', 'values' => $stokBerjalan,
                'info' => 'Total kavling dikurangi seluruh akad sejak proyek berdiri. Unit yang SPR-nya sudah disetujui tapi belum akad masih terhitung stok di sini.',
            ],
            // Dua baris berikut sengaja disembunyikan dulu: angkanya bersandar pada
            // progres fisik yang belum diisi lengkap oleh admin teknik, jadi belum
            // layak dibaca direksi. Hapus 'sembunyi' untuk menampilkannya lagi.
            [
                'key' => 'rumah_selesai', 'label' => 'Stok Rumah', 'icon' => 'home', 'color' => 'rose', 'values' => $rumahSelesai,
                'sembunyi' => true,
                'info' => 'Unit yang progres fisik bangunannya sudah 100 persen, terlepas dari sudah terjual atau belum.',
            ],
            [
                'key' => 'rumah_proses', 'label' => 'Rumah Proses Bangun', 'icon' => 'wrench', 'color' => 'orange', 'values' => $rumahProses,
                'sembunyi' => true,
                'info' => 'Unit yang progres fisiknya antara 1 sampai 99 persen — sedang dikerjakan. Diperbarui admin teknik lewat menu Teknik.',
            ],
        ];

        return compact('proyekList', 'metrics', 'totalKavling', 'komposisi');
    }

    /**
     * Target vs realisasi akad & penjualan per proyek, setahun dan per bulan.
     *
     * Realisasi akad = SPR berstatus akad menurut tanggal akad; penjualan = SPR yang
     * tidak batal menurut tanggal SPR. Target dari master Target Marketing (input
     * manual direktur). $sampai membatasi realisasi sampai tanggal tertentu — dipakai
     * laporan harian; dashboard menghitung setahun penuh.
     *
     * @return array<string, mixed>
     */
    public function marketing(int $tahun, ?CarbonImmutable $sampai = null): array
    {
        $tahunAwal = CarbonImmutable::create($tahun, 1, 1);
        $tahunAkhir = $tahunAwal->endOfYear();

        if ($sampai && $sampai->lt($tahunAkhir)) {
            $tahunAkhir = $sampai->endOfDay();
        }

        $proyekList = Proyek::orderBy('nama_proyek')->get();

        // Real akad per proyek — SPR status=akad, tgl_akad dalam tahun ini
        $akadReal = Spr::query()
            ->join('rumah', 'rumah.id', '=', 'spr.rumah_id')
            ->where('spr.status', 'akad')
            ->whereBetween('spr.tgl_akad', [$tahunAwal, $tahunAkhir])
            ->groupBy('rumah.proyek_id')
            ->pluck(DB::raw('COUNT(*)'), 'rumah.proyek_id');

        // Real penjualan per proyek — SPR baru (tanggal_spr) dalam tahun, exclude cancelled
        $penjualanReal = Spr::query()
            ->join('rumah', 'rumah.id', '=', 'spr.rumah_id')
            ->where('spr.status', '!=', 'cancelled')
            ->whereBetween('spr.tanggal_spr', [$tahunAwal, $tahunAkhir])
            ->groupBy('rumah.proyek_id')
            ->pluck(DB::raw('COUNT(*)'), 'rumah.proyek_id');

        // Target dari master TargetMarketing (input manual direktur) — SUM 12 bulan per proyek
        $targetSums = TargetMarketing::where('tahun', $tahun)
            ->selectRaw('proyek_id, SUM(target_akad) as sum_akad, SUM(target_penjualan) as sum_penjualan')
            ->groupBy('proyek_id')
            ->get()->keyBy('proyek_id');
        $akadTarget = [];
        $penjualanTarget = [];
        foreach ($proyekList as $p) {
            $akadTarget[$p->id] = (int) ($targetSums->get($p->id)?->sum_akad ?? 0);
            $penjualanTarget[$p->id] = (int) ($targetSums->get($p->id)?->sum_penjualan ?? 0);
        }

        // Rincian per bulan — dipakai kalau direktur memilih tampilan bulanan.
        // Angka setahun menyembunyikan bulan yang meleset: satu bulan panen bisa
        // menutupi lima bulan kosong.
        $bulanKosong = array_fill(1, 12, 0);

        $akadRealBulan = $this->perBulanPerProyek(
            Spr::query()->where('spr.status', 'akad')->whereBetween('spr.tgl_akad', [$tahunAwal, $tahunAkhir]),
            'spr.tgl_akad'
        );
        $penjualanRealBulan = $this->perBulanPerProyek(
            Spr::query()->where('spr.status', '!=', 'cancelled')->whereBetween('spr.tanggal_spr', [$tahunAwal, $tahunAkhir]),
            'spr.tanggal_spr'
        );

        $akadTargetBulan = [];
        $penjualanTargetBulan = [];
        foreach ($proyekList as $p) {
            $akadTargetBulan[$p->id] = $bulanKosong;
            $penjualanTargetBulan[$p->id] = $bulanKosong;
            $akadRealBulan[$p->id] ??= $bulanKosong;
            $penjualanRealBulan[$p->id] ??= $bulanKosong;
        }
        foreach (TargetMarketing::where('tahun', $tahun)->get() as $t) {
            if (! isset($akadTargetBulan[$t->proyek_id])) {
                continue;
            }
            $akadTargetBulan[$t->proyek_id][$t->bulan] = (int) $t->target_akad;
            $penjualanTargetBulan[$t->proyek_id][$t->bulan] = (int) $t->target_penjualan;
        }

        return compact(
            'proyekList', 'akadTarget', 'akadReal', 'penjualanTarget', 'penjualanReal',
            'akadTargetBulan', 'akadRealBulan', 'penjualanTargetBulan', 'penjualanRealBulan',
        );
    }

    /**
     * Tahun pilihan dropdown — dari data SPR yang ada.
     *
     * @return list<int>
     */
    public function tahunTersedia(): array
    {
        $tahunSql = $this->ekspresiTahun('tanggal_spr');
        $tahunSprMin = Spr::min(DB::raw($tahunSql)) ?: (int) now()->year;
        $tahunSprMax = max((int) now()->year, Spr::max(DB::raw($tahunSql)) ?: (int) now()->year);

        return range($tahunSprMax, $tahunSprMin);
    }

    /**
     * Ekspresi SQL untuk mengambil tahun dari kolom tanggal.
     *
     * YEAR() dan MONTH() hanya ada di MySQL — SQLite yang dipakai test suite tidak
     * mengenalnya, jadi dashboard ini dulu tidak bisa diuji sama sekali.
     */
    private function ekspresiTahun(string $kolom): string
    {
        return $this->pakaiMysql() ? "YEAR($kolom)" : "CAST(strftime('%Y', $kolom) AS INTEGER)";
    }

    private function ekspresiBulan(string $kolom): string
    {
        return $this->pakaiMysql() ? "MONTH($kolom)" : "CAST(strftime('%m', $kolom) AS INTEGER)";
    }

    private function pakaiMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Hitung jumlah SPR per proyek per bulan (1-12) untuk tahun terpilih.
     *
     * @return array<int, array<int, int>> [proyek_id => [bulan => jumlah]]
     */
    private function perBulanPerProyek($query, string $kolomTanggal): array
    {
        $bulan = $this->ekspresiBulan($kolomTanggal);

        $baris = $query
            ->join('rumah', 'rumah.id', '=', 'spr.rumah_id')
            ->selectRaw("rumah.proyek_id, $bulan as bulan, COUNT(*) as jml")
            ->groupBy('rumah.proyek_id', DB::raw($bulan))
            ->get();

        $hasil = [];
        foreach ($baris as $b) {
            $hasil[$b->proyek_id] ??= array_fill(1, 12, 0);
            $hasil[$b->proyek_id][(int) $b->bulan] = (int) $b->jml;
        }

        return $hasil;
    }
}
