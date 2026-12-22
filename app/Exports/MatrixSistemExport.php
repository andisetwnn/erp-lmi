<?php

namespace App\Exports;

use App\Models\Master\Proyek;
use App\Models\Matrix\MatrixUnit;
use App\Services\MatrixImportService;
use App\Services\MatrixSistemService;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Shared\Date as TanggalExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Matrix dari Sistem dalam susunan berkas Matrix Admin KPR: tiap tahap diberi label
 * lalu judul kolom dua baris, dengan letak kolom seperti berkas Matrix.
 *
 * Sheet-nya mengikuti tab Laporan Matrix — MIKRO, MAKRO, NON LOT, SUDAH AKAD — dengan
 * isi yang sama (22 Des 2026; sebelumnya MAKRO A dan MAKRO B terpisah dan batasnya
 * beda dengan tab). Susunan satu sheet dibangun sekali sebagai "lembar", lalu dipakai
 * untuk berkas unduhan maupun Tampilan Excel di layar, jadi keduanya selalu sama.
 */
class MatrixSistemExport
{
    /** Sheet => [tab, judul baris 1, label kisaran, peta kolom, baris label tahap pertama]. */
    public const SHEET = [
        'MIKRO' => ['mikro', 'DAFTAR MIKRO', 'MIKRO (≥ 80%)', 'berlot', 7],
        'MAKRO' => ['makro', 'DAFTAR MAKRO', 'MAKRO (< 80%)', 'berlot', 7],
        'NON LOT' => ['non-lot', 'PENGAJUAN LOT', null, 'non_lot', 6],
        'SUDAH AKAD' => ['akad', 'DATA KONSUMEN SUDAH AKAD', null, 'berlot', 4],
    ];

    private const UANG = ['ajb_notaris', 'total_harga_jual', 'kpr', 'bba', 'sbum', 'total_um', 'akumulasi_um', 'sisa_um', 'biaya_tambahan', 'bt_masuk'];

    /**
     * Kolom yang tidak ada di berkas Matrix Admin KPR, ditambahkan sesudah Keterangan
     * (16–17 Des 2026). % dan Sisa di berkas ini dihitung dari UM + biaya tambahan.
     */
    private const TAMBAHAN = [
        'sumber' => 'SUMBER LEAD',
        'promo' => 'PROMO',
        'biaya_tambahan' => 'BIAYA TAMBAHAN',
        'bt_masuk' => 'BIAYA TAMBAHAN MASUK',
    ];

    private const TANGGAL = ['tanggal', 'tgl_bayar_terakhir', 'bm', 'wcr', 'sp3k', 'exp_sp3k', 'lpa', 'rencana_akad'];

    public function __construct(private Proyek $proyek) {}

    public static function sheetUntukTab(string $tab): string
    {
        return collect(self::SHEET)->search(fn (array $s) => $s[0] === $tab) ?: 'MIKRO';
    }

    public function namaBerkas(): string
    {
        return 'MATRIX SISTEM '.strtoupper($this->proyek->nama_proyek).' '.now()->format('Y-m-d').'.xlsx';
    }

    public function spreadsheet(): Spreadsheet
    {
        $unit = app(MatrixSistemService::class)->unit($this->proyek->id);

        $buku = new Spreadsheet;
        $buku->removeSheetByIndex(0);
        $buku->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        foreach (self::SHEET as $nama => [$tab]) {
            $sheet = $buku->createSheet()->setTitle($nama);
            $this->tulis($sheet, $this->lembar($nama, MatrixSistemService::isiTab($unit, $tab)));
        }

        $buku->setActiveSheetIndex(0);

        return $buku;
    }

    /**
     * Susunan satu sheet: baris => [huruf kolom => [nilai, jenis]]. Jenis: judul,
     * tahap, kepala, teks, angka, uang, tanggal, persen. Tanggal berupa objek
     * tanggal, persen berupa pecahan (0,75 = 75%).
     *
     * @param  Collection<int, MatrixUnit>  $unit  urutannya dipertahankan di dalam tiap tahap
     *                                             Ikut dikembalikan per tahap (blok) beserta judul kolomnya, untuk tampilan Per Tahap.
     * @return array{baris: array<int, array<string, array{0: mixed, 1: string}>>, kolom: list<string>, lebar: array<string, int>, beku: int, kepala: array{0: array<string, string>, 1: array<string, string>}, blok: list<array{seksi: string, baris: list<array<string, array{0: mixed, 1: string}>>}>}
     */
    public function lembar(string $nama, Collection $unit): array
    {
        [, $judul, $kisaran, $peta, $r] = self::SHEET[$nama];
        $kolom = ($peta === 'non_lot' ? MatrixImportService::KOLOM_NON_LOT : MatrixImportService::KOLOM_BERLOT)
            + self::kolomTambahan($peta);
        $semuaKolom = self::hurufSampai(last(self::kolomTambahan($peta)));
        $baris = $this->kepala($nama, $judul, $kisaran);
        $blok = [];

        foreach (MatrixSistemService::URUTAN_TAHAP as $seksi) {
            $isi = $unit->where('seksi', $seksi)->values();

            if ($isi->isEmpty()) {
                continue;
            }

            $baris[$r++] = ['B' => [$seksi, 'tahap']];

            [$atas, $bawah] = $this->judulKolom($peta);
            $blok[] = ['seksi' => $seksi, 'baris' => []];
            foreach ([$atas, $bawah] as $judulBaris) {
                $baris[$r++] = collect($semuaKolom)->mapWithKeys(fn ($h) => [$h => [$judulBaris[$h] ?? '', 'kepala']])->all();
            }

            foreach ($isi as $i => $u) {
                $sel = ['A' => [$i + 1, 'angka']];
                foreach ($kolom as $field => $huruf) {
                    $nilai = $this->nilai($u, $field);
                    if ($nilai !== null && $nilai !== '') {
                        $sel[$huruf] = [$nilai, $this->jenis($field)];
                    }
                }
                $baris[$r++] = $sel;
                $blok[array_key_last($blok)]['baris'][] = $sel;
            }

            $r++;
        }

        return ['baris' => $baris, 'kolom' => $semuaKolom, 'lebar' => $this->lebar($peta), 'beku' => 2,
            'kepala' => $this->judulKolom($peta), 'blok' => $blok];
    }

    /** @return array<int, array<string, array{0: mixed, 1: string}>> */
    private function kepala(string $nama, string $judul, ?string $kisaran): array
    {
        if ($nama === 'SUDAH AKAD') {
            return [
                1 => ['B' => [$judul, 'judul']],
                2 => ['B' => ['PER TANGGAL', 'teks'], 'C' => [now()->startOfDay(), 'tanggal']],
            ];
        }

        return array_filter([
            1 => ['A' => [$judul, 'judul']],
            2 => ['A' => [strtoupper($this->proyek->nama_perumahan ?: $this->proyek->nama_proyek), 'teks']],
            3 => ['A' => [MatrixImportService::teksMinggu((int) ceil(now()->day / 7)), 'teks']],
            4 => $kisaran ? ['A' => [$kisaran, 'teks']] : null,
            5 => ['A' => [MatrixImportService::teksPeriode(now()->format('Y-m')), 'teks']],
        ]);
    }

    /** Nilai sel dalam bentuk berkas Matrix: progres dan % sebagai pecahan. */
    private function nilai(MatrixUnit $u, string $field): mixed
    {
        $v = $u->getAttribute($field);

        return match (true) {
            $v === null => null,
            in_array($field, self::TANGGAL, true) => $v->copy()->startOfDay(),
            in_array($field, self::UANG, true) => (float) $v,
            $field === 'progres' => (float) $v / 100,
            $field === 'persen_um' => (float) $v,
            $field === 'nomor_unit' => (int) $v,
            in_array($field, ['luas_bangunan', 'luas_tanah'], true) => (int) $v,
            default => (string) $v,
        };
    }

    private function jenis(string $field): string
    {
        return match (true) {
            in_array($field, self::TANGGAL, true) => 'tanggal',
            in_array($field, self::UANG, true) => 'uang',
            in_array($field, ['persen_um', 'progres'], true) => 'persen',
            in_array($field, ['nomor_unit', 'luas_bangunan', 'luas_tanah'], true) => 'angka',
            default => 'teks',
        };
    }

    /** @return array{0: array<string, string>, 1: array<string, string>} judul kolom baris atas dan bawah */
    private function judulKolom(string $peta): array
    {
        $atas = $peta === 'non_lot'
            ? ['A' => 'NO', 'B' => 'NAMA KONSUMEN', 'C' => 'BLOK', 'D' => 'NO', 'E' => 'SALES', 'F' => 'TANGGAL', 'G' => 'TYPE', 'I' => 'TYPE',
                'J' => 'LOT', 'K' => 'PROGRES RUMAH (%)', 'L' => 'AJB NOTARIS', 'M' => 'TOTAL HARGA JUAL', 'N' => 'KPR', 'O' => 'BBA', 'P' => 'SBUM',
                'Q' => 'UM SETELAH DI KURANG SBUM', 'R' => 'TGL BAYAR TERAKHIR', 'S' => 'AKUMULASI UANG MUKA', 'T' => '%', 'U' => 'SISA UANG MUKA',
                'V' => 'ADMIN KPR', 'AB' => 'KODE BANK', 'AE' => 'LEGAL', 'AH' => 'SIKUMBANG', 'AI' => 'KTP', 'AJ' => 'KETERANGAN']
            : ['A' => 'NO', 'B' => 'NAMA', 'C' => 'BLOK', 'D' => 'NO', 'E' => 'SALES', 'F' => 'TANGGAL', 'G' => 'TYPE', 'I' => 'TYPE',
                'J' => 'LOT', 'K' => 'SUB-CONT', 'L' => 'PROGRES', 'M' => 'AJB NOTARIS', 'N' => 'TOTAL HARGA JUAL', 'O' => 'KPR', 'P' => 'SBUM',
                'Q' => 'UANG MUKA', 'U' => 'TARGET MASUK UM', 'V' => 'ADMIN KPR', 'AB' => 'KODE BANK', 'AE' => 'LEGAL', 'AH' => 'TEKNIK',
                'AL' => 'SIKUMBANG', 'AM' => 'KTP', 'AN' => 'KETERANGAN'];
        foreach (self::kolomTambahan($peta) as $field => $huruf) {
            $atas[$huruf] = self::TAMBAHAN[$field];
        }

        $bawah = ['G' => 'LB', 'H' => 'LT', 'V' => 'BM', 'W' => 'WCR', 'X' => 'SP3K', 'Y' => 'EXP SP3K', 'Z' => 'LPA', 'AA' => 'RENCANA AKAD',
            'AB' => 'KO', 'AC' => 'FL', 'AD' => 'TA', 'AE' => 'IMB', 'AF' => 'SLF', 'AG' => 'HGB']
            + ($peta === 'non_lot' ? [] : ['Q' => 'TOTAL UM', 'R' => 'TGL BAYAR TERAKHIR', 'S' => 'AKUMULASI UM MASUK', 'T' => '%',
                'AH' => 'SA', 'AI' => 'JA', 'AJ' => 'KW', 'AK' => 'SB']);

        return [$atas, $bawah];
    }

    /** @return array<string, string> field → huruf kolom, mulai tepat sesudah Keterangan. */
    private static function kolomTambahan(string $peta): array
    {
        $huruf = $peta === 'non_lot' ? ['AK', 'AL', 'AM', 'AN'] : ['AO', 'AP', 'AQ', 'AR'];

        return array_combine(array_keys(self::TAMBAHAN), $huruf);
    }

    /** @return list<string> A, B, … sampai huruf akhir */
    private static function hurufSampai(string $akhir): array
    {
        $huruf = [];
        for ($h = 'A'; $h !== $akhir; $h++) {
            $huruf[] = $h;
        }
        $huruf[] = $akhir;

        return $huruf;
    }

    /** @return array<string, int> lebar kolom dalam satuan Excel (± lebar satu huruf) */
    private function lebar(string $peta): array
    {
        $lebar = ['A' => 5, 'B' => 30, 'C' => 6, 'D' => 5, 'E' => 12, 'F' => 11, 'G' => 5, 'H' => 5, 'I' => 10, 'J' => 5, 'K' => 10, 'L' => 9,
            'M' => 13, 'N' => 13, 'O' => 13, 'P' => 11, 'Q' => 13, 'R' => 11, 'S' => 13, 'T' => 6, 'U' => 13, 'V' => 11, 'W' => 11, 'X' => 11,
            'Y' => 11, 'Z' => 11, 'AA' => 11, 'AB' => 6, 'AC' => 6, 'AD' => 6, 'AE' => 14, 'AF' => 10, 'AG' => 18,
            'AH' => 8, 'AI' => 8, 'AJ' => 24, 'AK' => 8, 'AL' => 10, 'AM' => 10, 'AN' => 24];
        foreach (array_combine(array_keys(self::TAMBAHAN), [16, 26, 14, 14]) as $field => $l) {
            $lebar[self::kolomTambahan($peta)[$field]] = $l;
        }

        return $lebar;
    }

    /** @param  array{baris: array<int, array<string, array{0: mixed, 1: string}>>, kolom: list<string>, lebar: array<string, int>}  $lembar */
    private function tulis(Worksheet $sheet, array $lembar): void
    {
        $akhir = last($lembar['kolom']);

        foreach ($lembar['baris'] as $r => $sel) {
            if (head($sel)[1] === 'kepala') {
                $gaya = $sheet->getStyle('A'.$r.':'.$akhir.$r);
                $gaya->getFont()->setBold(true);
                $gaya->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
                $gaya->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
                $gaya->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            }

            foreach ($sel as $huruf => [$nilai, $jenis]) {
                if ($nilai === '') {
                    continue;
                }

                $k = $huruf.$r;
                $sheet->setCellValue($k, $jenis === 'tanggal' ? TanggalExcel::PHPToExcel($nilai) : $nilai);

                match ($jenis) {
                    'tanggal' => $sheet->getStyle($k)->getNumberFormat()->setFormatCode('dd/mm/yyyy'),
                    'uang' => $sheet->getStyle($k)->getNumberFormat()->setFormatCode('#,##0'),
                    'persen' => $sheet->getStyle($k)->getNumberFormat()->setFormatCode('0%'),
                    'judul' => $sheet->getStyle($k)->getFont()->setBold(true)->setSize(12),
                    'tahap' => $sheet->getStyle($k)->getFont()->setBold(true),
                    default => null,
                };
            }
        }

        foreach ($lembar['lebar'] as $huruf => $l) {
            $sheet->getColumnDimension($huruf)->setWidth($l);
        }

        // Nama konsumen tetap terlihat saat tabel digeser ke kanan.
        $sheet->freezePane('C1');
    }
}
