<?php

namespace App\Exports;

use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Proyek;
use App\Services\ProgresTeknikService;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Progres semua unit dalam format berkas "PROGRES SEMUA UNIT" Admin Teknik: judul di
 * baris 1–2, kolom NO | UNIT | PROGRES | LOT di baris 3, data mulai baris 4, unit
 * ditulis "DA 02" dan progres sebagai persen. Subcon & SPK ditambahkan di kanan
 * supaya susunan kolom aslinya tidak bergeser bagi yang sudah terbiasa.
 */
class ProgresSemuaUnitExport
{
    private const BARIS_AWAL = 4;

    private const LEBAR = ['A' => 6, 'B' => 10, 'C' => 11, 'D' => 7, 'E' => 22, 'F' => 28];

    public function __construct(private Proyek $proyek, private ProgresTeknikUnggahan $unggahan) {}

    public function namaBerkas(): string
    {
        return 'PROGRES SEMUA UNIT '.$this->unggahan->tanggal_progres->format('Y-m-d').'.xlsx';
    }

    public function spreadsheet(): Spreadsheet
    {
        $buku = new Spreadsheet;
        $buku->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $sheet = $buku->getActiveSheet()->setTitle('Sheet1');

        $sheet->setCellValue('A1', 'REKAP PROGRES MINGGUAN');
        $sheet->setCellValue('A2', 'PROYEK '.strtoupper($this->proyek->nama_perumahan ?: $this->proyek->nama_proyek)
            .' · PER '.strtoupper($this->unggahan->tanggal_progres->translatedFormat('d F Y')));
        $sheet->getStyle('A1:A2')->getFont()->setBold(true);
        $sheet->fromArray(['NO', 'UNIT', 'PROGRES', 'LOT', 'SUBCON', 'SPK'], null, 'A3');

        // Semua unit, termasuk SPK yang sudah selesai, urut LOT seperti berkas aslinya.
        $semua = collect(ProgresTeknikService::progresSemuaUnit($this->unggahan, true))
            ->sort(fn ($a, $b) => strnatcasecmp($a['lot'], $b['lot']) ?: strnatcasecmp($a['nomor'], $b['nomor']));

        $r = self::BARIS_AWAL;
        foreach ($semua as $lot) {
            foreach ($lot['unit'] as $u) {
                $sheet->fromArray([
                    $r - self::BARIS_AWAL + 1,
                    str_replace('-', ' ', $u['kode']),
                    round($u['progres'] / 100, 4),
                    $lot['lot'],
                    $lot['subcon'],
                    $lot['nomor'],
                ], null, 'A'.$r);
                $r++;
            }
        }

        $akhir = max(self::BARIS_AWAL, $r - 1);
        $sheet->getStyle('C'.self::BARIS_AWAL.':C'.$akhir)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_PERCENTAGE_00);
        $sheet->getStyle('A3:F3')->getFont()->setBold(true);
        $sheet->getStyle('A3:F'.$akhir)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('A3:D'.$akhir)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        foreach (self::LEBAR as $kolom => $lebar) {
            $sheet->getColumnDimension($kolom)->setWidth($lebar);
        }

        return $buku;
    }
}
