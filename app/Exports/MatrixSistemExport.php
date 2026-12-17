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
 * Matrix dari Sistem dalam susunan berkas Matrix Admin KPR: sheet MIKRO, MAKRO A,
 * MAKRO B, NON LOT, dan SUDAH AKAD; tiap tahap diberi label lalu judul kolom dua
 * baris. Letak kolomnya memakai peta yang sama dengan pembaca Matrix, jadi berkas
 * ini bisa diunggah ulang tanpa diubah.
 */
class MatrixSistemExport
{
    /** Sheet => [kategori, judul baris 1, label kisaran, peta kolom, baris label tahap pertama]. */
    private const SHEET = [
        'MIKRO' => ['mikro', 'DAFTAR MIKRO', 'MIKRO (100%)', 'berlot', 7],
        'MAKRO A' => ['makro_a', 'DAFTAR MAKRO A', 'MAKRO A (≥ 50%)', 'berlot', 7],
        'MAKRO B' => ['makro_b', 'DAFTAR MAKRO B', 'MAKRO B (< 50%)', 'berlot', 7],
        'NON LOT' => ['non_lot', 'PENGAJUAN LOT', null, 'non_lot', 6],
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

        foreach (self::SHEET as $nama => [$kategori, $judul, $kisaran, $peta, $barisAwal]) {
            $sheet = $buku->createSheet()->setTitle($nama);
            $kolom = ($peta === 'non_lot' ? MatrixImportService::KOLOM_NON_LOT : MatrixImportService::KOLOM_BERLOT)
                + self::kolomTambahan($peta);

            $this->kepala($sheet, $nama, $judul, $kisaran);
            $this->isi($sheet, $unit->where('kategori', $kategori), $kolom, $peta, $barisAwal);
            $this->rapikan($sheet, $peta);
        }

        $buku->setActiveSheetIndex(0);

        return $buku;
    }

    private function kepala(Worksheet $sheet, string $nama, string $judul, ?string $kisaran): void
    {
        $proyek = strtoupper($this->proyek->nama_perumahan ?: $this->proyek->nama_proyek);
        $minggu = MatrixImportService::teksMinggu((int) ceil(now()->day / 7));
        $periode = MatrixImportService::teksPeriode(now()->format('Y-m'));

        if ($nama === 'SUDAH AKAD') {
            $sheet->setCellValue('B1', $judul);
            $sheet->setCellValue('B2', 'PER TANGGAL');
            $sheet->setCellValue('C2', TanggalExcel::PHPToExcel(now()->startOfDay()));
            $sheet->getStyle('C2')->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            $sheet->getStyle('B1')->getFont()->setBold(true)->setSize(12);

            return;
        }

        $sheet->setCellValue('A1', $judul);
        $sheet->setCellValue('A2', $proyek);
        $sheet->setCellValue('A3', $minggu);
        if ($kisaran) {
            $sheet->setCellValue('A4', $kisaran);
        }
        $sheet->setCellValue('A5', $periode);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(12);
    }

    /**
     * Satu blok per tahap: label tahap, judul kolom dua baris, lalu barisnya.
     *
     * @param  Collection<int, MatrixUnit>  $unit
     * @param  array<string, string>  $kolom
     */
    private function isi(Worksheet $sheet, Collection $unit, array $kolom, string $peta, int $r): void
    {
        foreach (MatrixSistemService::URUTAN_TAHAP as $seksi) {
            $baris = $unit->where('seksi', $seksi)->values();

            if ($baris->isEmpty()) {
                continue;
            }

            $sheet->setCellValue('B'.$r, $seksi);
            $sheet->getStyle('B'.$r)->getFont()->setBold(true);
            $r++;

            $this->judulKolom($sheet, $r, $peta);
            $r += 2;

            foreach ($baris as $i => $u) {
                $sheet->setCellValue('A'.$r, $i + 1);

                foreach ($kolom as $field => $huruf) {
                    $nilai = $this->nilai($u, $field);

                    if ($nilai === null || $nilai === '') {
                        continue;
                    }

                    $sheet->setCellValue($huruf.$r, $nilai);

                    match (true) {
                        in_array($field, self::TANGGAL, true) => $sheet->getStyle($huruf.$r)->getNumberFormat()->setFormatCode('dd/mm/yyyy'),
                        in_array($field, self::UANG, true) => $sheet->getStyle($huruf.$r)->getNumberFormat()->setFormatCode('#,##0'),
                        in_array($field, ['persen_um', 'progres'], true) => $sheet->getStyle($huruf.$r)->getNumberFormat()->setFormatCode('0%'),
                        default => null,
                    };
                }

                $r++;
            }

            $r++;
        }
    }

    /** Nilai sel dalam bentuk berkas Matrix: tanggal angka seri Excel, progres dan % sebagai pecahan. */
    private function nilai(MatrixUnit $u, string $field): mixed
    {
        $v = $u->getAttribute($field);

        return match (true) {
            $v === null => null,
            in_array($field, self::TANGGAL, true) => TanggalExcel::PHPToExcel($v->copy()->startOfDay()),
            in_array($field, self::UANG, true) => (float) $v,
            $field === 'progres' => (float) $v / 100,
            $field === 'persen_um' => (float) $v,
            $field === 'nomor_unit' => (int) $v,
            in_array($field, ['luas_bangunan', 'luas_tanah'], true) => (int) $v,
            default => (string) $v,
        };
    }

    private function judulKolom(Worksheet $sheet, int $r, string $peta): void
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

        foreach ($atas as $huruf => $teks) {
            $sheet->setCellValue($huruf.$r, $teks);
        }
        foreach ($bawah as $huruf => $teks) {
            $sheet->setCellValue($huruf.($r + 1), $teks);
        }

        $akhir = last(self::kolomTambahan($peta));
        $gaya = $sheet->getStyle('A'.$r.':'.$akhir.($r + 1));
        $gaya->getFont()->setBold(true);
        $gaya->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $gaya->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
        $gaya->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    }

    /** @return array<string, string> field → huruf kolom, mulai tepat sesudah Keterangan. */
    private static function kolomTambahan(string $peta): array
    {
        $huruf = $peta === 'non_lot' ? ['AK', 'AL', 'AM', 'AN'] : ['AO', 'AP', 'AQ', 'AR'];

        return array_combine(array_keys(self::TAMBAHAN), $huruf);
    }

    private function rapikan(Worksheet $sheet, string $peta): void
    {
        $lebar = ['A' => 5, 'B' => 30, 'C' => 6, 'D' => 5, 'E' => 12, 'F' => 11, 'G' => 5, 'H' => 5, 'I' => 10, 'J' => 5, 'K' => 10, 'L' => 9,
            'M' => 13, 'N' => 13, 'O' => 13, 'P' => 11, 'Q' => 13, 'R' => 11, 'S' => 13, 'T' => 6, 'U' => 13, 'V' => 11, 'W' => 11, 'X' => 11,
            'Y' => 11, 'Z' => 11, 'AA' => 11, 'AB' => 6, 'AC' => 6, 'AD' => 6, 'AE' => 14, 'AF' => 10, 'AG' => 18,
            'AH' => 8, 'AI' => 8, 'AJ' => 24, 'AK' => 8, 'AL' => 10, 'AM' => 10, 'AN' => 24];
        foreach (array_combine(array_keys(self::TAMBAHAN), [16, 26, 14, 14]) as $field => $l) {
            $lebar[self::kolomTambahan($peta)[$field]] = $l;
        }

        foreach ($lebar as $huruf => $l) {
            $sheet->getColumnDimension($huruf)->setWidth($l);
        }

        // Nama konsumen tetap terlihat saat tabel digeser ke kanan.
        $sheet->freezePane('C1');
    }
}
