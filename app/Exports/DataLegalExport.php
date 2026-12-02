<?php

namespace App\Exports;

use App\Models\Master\BankKpr;
use App\Models\Master\Perusahaan;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Data Sertifikat per unit dalam format Excel tim legal ("DATA PERUM …"): judul di
 * baris 1, judul kolom bertingkat di baris 2–3, nama perusahaan di baris 4, data
 * mulai baris 5 — supaya Admin Legal mengirim berkas yang sama seperti sebelum
 * memakai ERP. Nama konsumen, tanggal akad, dan bank diisi untuk unit yang sudah
 * akad saja, mengikuti kebiasaan berkas aslinya.
 */
class DataLegalExport
{
    private const BARIS_AWAL = 5;

    /** Kolom berisi teks yang harus tetap teks (nomor, NIB, tanggal ditulis "dd-mm-yyyy"). */
    private const KOLOM_TEKS = ['B', 'C', 'D', 'E', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T', 'V'];

    private const LEBAR = [
        'A' => 5, 'B' => 37.57, 'C' => 8, 'D' => 8, 'E' => 22, 'F' => 9, 'G' => 34.29, 'H' => 10.43,
        'I' => 27.14, 'J' => 11, 'K' => 23, 'L' => 11, 'M' => 26, 'N' => 9, 'O' => 11, 'P' => 10,
        'Q' => 11, 'R' => 8, 'S' => 18, 'T' => 18.43, 'U' => 6, 'V' => 24.57,
    ];

    public function __construct(private Proyek $proyek) {}

    public function namaBerkas(): string
    {
        return 'DATA PERUM '.strtoupper($this->proyek->nama_perumahan ?: $this->proyek->nama_proyek).' '.now()->format('Y-m-d').'.xlsx';
    }

    public function spreadsheet(): Spreadsheet
    {
        $buku = new Spreadsheet;
        $buku->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
        $sheet = $buku->getActiveSheet()->setTitle('Sheet1');

        $this->judul($sheet);

        $r = self::BARIS_AWAL;
        foreach ($this->baris() as $i => $isi) {
            $sheet->setCellValue('A'.$r, $i + 1);

            foreach ($isi as $kolom => $nilai) {
                if ($nilai === null || $nilai === '') {
                    continue;
                }

                in_array($kolom, self::KOLOM_TEKS, true)
                    ? $sheet->setCellValueExplicit($kolom.$r, (string) $nilai, DataType::TYPE_STRING)
                    : $sheet->setCellValue($kolom.$r, $nilai);
            }

            $r++;
        }

        $akhir = max(self::BARIS_AWAL, $r - 1);
        foreach (self::KOLOM_TEKS as $kolom) {
            $sheet->getStyle($kolom.self::BARIS_AWAL.':'.$kolom.$akhir)->getNumberFormat()->setFormatCode('@');
        }
        $sheet->getStyle('A'.self::BARIS_AWAL.':V'.$akhir)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('B'.self::BARIS_AWAL.':B'.$akhir)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_GENERAL);

        foreach (self::LEBAR as $kolom => $lebar) {
            $sheet->getColumnDimension($kolom)->setWidth($lebar);
        }

        return $buku;
    }

    private function judul(Worksheet $sheet): void
    {
        $perusahaan = strtoupper((string) (Perusahaan::value('nama') ?? 'PT. LANGIT MEMBANGUN INDONESIA'));
        $lokasi = trim(collect([
            $this->proyek->desa ? 'DESA '.strtoupper($this->proyek->desa) : null,
            $this->proyek->kecamatan ? 'KECAMATAN '.strtoupper($this->proyek->kecamatan) : null,
        ])->filter()->implode(' , ').($this->proyek->kota_kabupaten ? ' KAB. '.strtoupper($this->proyek->kota_kabupaten) : ''));

        $sheet->setCellValue('B1', 'DATA PERUMAHAN '.strtoupper($this->proyek->nama_perumahan ?: $this->proyek->nama_proyek)
            .' " '.$perusahaan.' " '.$lokasi);
        $sheet->setCellValue('B4', $perusahaan);
        $sheet->getStyle('B1')->getFont()->setBold(true);
        $sheet->getStyle('B4')->getFont()->setBold(true);

        $judul = [
            'A2' => 'NO', 'B2' => 'NAMA KONSUMEN', 'C2' => 'BLOK', 'D2' => 'TYPE',
            'E2' => 'SHGB I', 'E3' => 'NO / NIBEL', 'F3' => 'LUAS(M2)',
            'G2' => 'SHGB II', 'G3' => 'NO/NIB', 'H3' => 'LUAS(M2)',
            'I2' => 'IMB/P B G  PECAHAN', 'I3' => 'NOMOR', 'J3' => 'TANGGAL',
            'K2' => 'SPPT PBB', 'K3' => 'PECAHAN NOP',
            'L2' => 'AKAD', 'L3' => 'TGL', 'M2' => 'BANK',
            'N2' => 'PPJB', 'N3' => 'NOMOR', 'O3' => 'TANGGAL',
            'P2' => 'AJB', 'P3' => 'NO', 'Q3' => 'TGL',
            'R2' => 'NOT', 'R3' => 'PPAT',
            'S2' => 'BALIK NAMA STP ELEKTRONIK', 'S3' => 'N I B', 'T3' => 'TANGGAL',
            'U2' => 'LOT', 'V2' => 'KETERANGAN',
        ];
        foreach ($judul as $sel => $teks) {
            $sheet->setCellValue($sel, $teks);
        }

        foreach (['A2:A3', 'B2:B3', 'C2:C3', 'D2:D3', 'E2:F2', 'G2:H2', 'I2:J2', 'M2:M3', 'N2:O2', 'P2:Q2', 'S2:T2', 'U2:U3', 'V2:V3'] as $gabung) {
            $sheet->mergeCells($gabung);
        }

        $kepala = $sheet->getStyle('A2:V3');
        $kepala->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $kepala->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $kepala->getBorders()->getOutline()->setBorderStyle(Border::BORDER_MEDIUM);
        $sheet->getRowDimension(2)->setRowHeight(16.5);
        $sheet->getRowDimension(3)->setRowHeight(16.5);
    }

    /**
     * Satu baris per unit di master, urut blok lalu nomor.
     *
     * @return list<array<string, mixed>>
     */
    private function baris(): array
    {
        $namaBank = BankKpr::pluck('nama', 'kode');
        $tgl = fn ($d) => $d?->format('d-m-Y');
        $luas = fn ($v) => $v === null ? null : (float) $v;

        return Rumah::with([
            'tipeRumah:id,luas_bangunan,luas_tanah',
            'sertifikat',
            'sprAktif',
            'sprAktif.prospectCustomer:id,nama_lengkap',
            'sprAktif.pemberkasan:id,spr_id,bank_kode',
        ])
            ->where('proyek_id', $this->proyek->id)
            ->orderBy('blok')
            ->orderBy(DB::raw('LENGTH(nomor_unit)'))
            ->orderBy('nomor_unit')
            ->get()
            ->map(function (Rumah $r) use ($namaBank, $tgl, $luas) {
                $s = $r->sertifikat;
                $spr = $r->sprAktif?->status === 'akad' ? $r->sprAktif : null;
                $tipe = $r->tipeRumah;
                $balikNama = $s?->balik_nama_tanggal
                    ? ltrim(($s->balik_nama_kode ? $s->balik_nama_kode.'/' : '').$tgl($s->balik_nama_tanggal), '/')
                    : null;
                $bank = $spr?->jenis_pembayaran && $spr->jenis_pembayaran !== 'kpr'
                    ? 'TUNAI'
                    : ($spr?->pemberkasan?->bank_kode ? strtoupper($namaBank[$spr->pemberkasan->bank_kode] ?? $spr->pemberkasan->bank_kode) : null);

                return [
                    'B' => $spr?->prospectCustomer?->nama_lengkap ? strtoupper($spr->prospectCustomer->nama_lengkap) : null,
                    'C' => str_replace('-', '', (string) $r->kode_unit),
                    'D' => $tipe ? (int) $tipe->luas_bangunan.'/'.(int) $tipe->luas_tanah : null,
                    'E' => $s?->nib,
                    'F' => $luas($s?->luas_sertifikat),
                    'G' => $s?->nib_2,
                    'H' => $s?->luas_sertifikat_2,
                    'I' => $s?->pbg_nomor,
                    'J' => $tgl($s?->pbg_tanggal),
                    'K' => $s?->nop_pbb,
                    'L' => $tgl($spr?->tgl_akad),
                    'M' => $bank,
                    'N' => $s?->ppjb_nomor,
                    // Di berkas legal, tanggal PPJB selalu sama dengan tanggal akad.
                    'O' => $tgl($spr?->tgl_akad),
                    'P' => $s?->ajb_nomor,
                    'Q' => $tgl($s?->ajb_tanggal),
                    'R' => $s?->ppat,
                    'S' => $balikNama ? $s->nib : null,
                    'T' => $balikNama,
                    'U' => $r->lot,
                    'V' => $s?->catatan,
                ];
            })
            ->values()
            ->all();
    }
}
