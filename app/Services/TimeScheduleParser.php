<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;
use Throwable;

/**
 * Membaca sheet "TIME SCHEDULE" dari berkas Excel bobot rumah (port dari Opname Teknik Delta).
 *
 * Bentuk yang dikenali (baris judul dicari otomatis):
 *   NO | URAIAN PEKERJAAN | BOBOT % | MULAI | SELESAI | DURASI | M1..Mn
 *   - kolom NO berisi angka romawi (I, II, …) → judul grup; bila grup itu langsung
 *     berbobot, ia dianggap satu pekerjaan tunggal
 *   - kolom NO angka biasa → item pekerjaan dengan bobot dan minggu mulai/durasi
 *
 * Rumus yang merujuk berkas lain (=[1]BOBOT!L11) dibaca dari nilai yang disimpan Excel.
 */
class TimeScheduleParser
{
    private const ROMAWI = ['I', 'II', 'III', 'IV', 'V', 'VI', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII', 'XIII', 'XIV', 'XV', 'XVI', 'XVII', 'XVIII', 'XIX', 'XX'];

    /**
     * @return array{grup: list<array{kode: string, nama: string, items: list<array{nama: string, bobot: float, minggu_ke: int, durasi_minggu: int}>}>, total: float}
     */
    public function baca(string $path): array
    {
        $buku = IOFactory::createReaderForFile($path)->load($path);

        $sheet = collect($buku->getAllSheets())->first(fn (Worksheet $s) => stripos($s->getTitle(), 'time schedule') !== false);

        if (! $sheet) {
            throw new RuntimeException('Sheet "TIME SCHEDULE" tidak ditemukan. Sheet yang ada: '.implode(', ', $buku->getSheetNames()).'.');
        }

        $baris = $this->barisDenganNilai($sheet);
        $judul = $this->barisJudul($baris);
        $kolom = $this->petaKolom($baris[$judul]);

        $grup = [];
        $aktif = -1;

        for ($r = $judul + 1; $r < count($baris); $r++) {
            $row = $baris[$r];
            $kode = strtoupper(trim((string) ($row[$kolom['no']] ?? '')));
            $nama = trim((string) ($row[$kolom['nama']] ?? ''));
            $bobot = $row[$kolom['bobot']] ?? null;
            $mulai = $row[$kolom['mulai']] ?? null;
            $selesai = isset($kolom['selesai']) ? ($row[$kolom['selesai']] ?? null) : null;
            $durasi = isset($kolom['durasi']) ? ($row[$kolom['durasi']] ?? null) : null;

            if (in_array($kode, self::ROMAWI, true) && $nama !== '') {
                $grup[] = ['kode' => $kode, 'nama' => $nama, 'items' => []];
                $aktif = count($grup) - 1;

                // Grup yang langsung berbobot = satu pekerjaan tunggal.
                if (is_numeric($bobot) && (float) $bobot > 0) {
                    $grup[$aktif]['items'][] = $this->item($nama, $bobot, $mulai, $selesai, $durasi);
                }

                continue;
            }

            if ($aktif >= 0 && $nama !== '' && is_numeric($bobot) && (float) $bobot > 0) {
                $grup[$aktif]['items'][] = $this->item($nama, $bobot, $mulai, $selesai, $durasi);
            }
        }

        $grup = array_values(array_filter($grup, fn ($g) => $g['items'] !== []));

        if ($grup === []) {
            throw new RuntimeException('Tidak ada pekerjaan berbobot yang terbaca di sheet TIME SCHEDULE.');
        }

        $total = round(array_sum(array_map(fn ($g) => array_sum(array_column($g['items'], 'bobot')), $grup)), 4);

        return ['grup' => $grup, 'total' => $total];
    }

    /** @return array{nama: string, bobot: float, minggu_ke: int, durasi_minggu: int} */
    private function item(string $nama, mixed $bobot, mixed $mulai, mixed $selesai, mixed $durasi): array
    {
        $mingguKe = is_numeric($mulai) ? max(1, (int) $mulai) : 1;
        $lama = is_numeric($durasi) && (int) $durasi > 0
            ? (int) $durasi
            : (is_numeric($selesai) ? max(1, (int) $selesai - $mingguKe + 1) : 1);

        return ['nama' => $nama, 'bobot' => round((float) $bobot, 4), 'minggu_ke' => $mingguKe, 'durasi_minggu' => $lama];
    }

    /**
     * Isi sheet sebagai larik, dengan rumus diganti nilai tersimpannya.
     *
     * @return list<list<mixed>>
     */
    private function barisDenganNilai(Worksheet $sheet): array
    {
        $baris = $sheet->toArray(null, false, false, false);
        $maksBaris = $sheet->getHighestDataRow();
        $maksKolom = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());

        for ($r = 1; $r <= $maksBaris; $r++) {
            for ($c = 1; $c <= $maksKolom; $c++) {
                $sel = $sheet->getCell([$c, $r]);

                if (! $sel->isFormula()) {
                    continue;
                }

                $tersimpan = $sel->getOldCalculatedValue();

                if ($tersimpan === null) {
                    try {
                        $tersimpan = $sel->getCalculatedValue();
                    } catch (Throwable) {
                        $tersimpan = null;
                    }
                }

                $baris[$r - 1][$c - 1] = $tersimpan;
            }
        }

        return array_values($baris);
    }

    /** @param  list<list<mixed>>  $baris */
    private function barisJudul(array $baris): int
    {
        foreach ($baris as $i => $row) {
            if ($i > 30) {
                break;
            }

            $gabung = mb_strtoupper(implode('|', array_map(fn ($v) => trim((string) ($v ?? '')), array_slice($row, 0, 15))));

            if (str_contains($gabung, 'BOBOT') && str_contains($gabung, 'MULAI')) {
                return $i;
            }
        }

        throw new RuntimeException('Baris judul (NO / URAIAN / BOBOT / MULAI) tidak ditemukan di sheet TIME SCHEDULE.');
    }

    /**
     * @param  list<mixed>  $judul
     * @return array<string, int>
     */
    private function petaKolom(array $judul): array
    {
        $kolom = ['no' => 0, 'nama' => 1];

        foreach ($judul as $c => $v) {
            $u = mb_strtoupper(trim((string) ($v ?? '')));

            match (true) {
                $u === 'NO' => $kolom['no'] = $c,
                str_contains($u, 'URAIAN') => $kolom['nama'] = $c,
                str_contains($u, 'BOBOT') => $kolom['bobot'] = $c,
                $u === 'MULAI' => $kolom['mulai'] = $c,
                $u === 'SELESAI' => $kolom['selesai'] = $c,
                $u === 'DURASI' => $kolom['durasi'] = $c,
                default => null,
            };
        }

        if (! isset($kolom['bobot'], $kolom['mulai'])) {
            throw new RuntimeException('Kolom BOBOT atau MULAI tidak ditemukan di baris judul.');
        }

        return $kolom;
    }
}
