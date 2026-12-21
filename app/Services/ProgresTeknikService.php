<?php

namespace App\Services;

use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Rumah;
use App\Models\Master\RumahProgresLog;
use App\Models\Master\Subcon;
use App\Models\Teknik\Spk;
use App\Models\Teknik\SpkLot;
use App\Models\Teknik\SpkUnit;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as TanggalExcel;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel progres mingguan Admin Teknik (10 Des 2026) → progres, LOT, subcon per unit,
 * dan daftar SPK rumah beserta unitnya.
 *
 * Satu sheet = satu SPK subkon per lot, mis. "Denny Lot 5A Blok(AC&CA)". Di tiap
 * sheet, baris judul berisi pasangan kolom "Blok | No."; tepat di bawahnya kode
 * unitnya, dan baris "JUMLAH TOTAL" memuat total progres tiap unit.
 *
 * Letaknya tidak seragam antar-sheet — kolom unit mulai di E atau H, total ada di
 * baris JUMLAH TOTAL atau baris sesudahnya, dan di satu sheet tertulis di kolom
 * Blok, bukan No. — jadi semuanya dicari, bukan memakai alamat sel tetap.
 *
 * Nomor SPK dan nama subkon ada di sheet REKAP (lot yang masih berjalan) dan ARSIP
 * REKAP (lengkap sejak lot 1). Tiap baris SPK dicocokkan ke sheet-nya lewat nomor
 * lot, blok, dan jumlah unit; daftar unit SPK diambil dari sheet itu, bukan dari
 * teks "TYPE BLOK" yang diketik bebas dan kadang salah ketik.
 */
class ProgresTeknikService
{
    /** Sheet rangkuman & jadwal yang tidak berisi progres per unit. */
    private const SHEET_LAIN = '/^\s*(BOBOT|ARSIP|REKAP|PROGRESS M\d|TIME SCHEDULE)/i';

    /** Sheet daftar SPK: "REKAP" (terbaru) dan "ARSIP REKAP". */
    private const SHEET_REKAP = '/^\s*(ARSIP\s+)?REKAP\s*$/i';

    /** Batas area yang dibaca. Beberapa sheet berformat sampai jauh ke bawah dan menghabiskan memori. */
    private const MAKS_BARIS = 400;

    private const MAKS_KOLOM = 80;

    /** Baris judul Blok/No. selalu ada di bagian atas sheet. */
    private const MAKS_BARIS_JUDUL = 30;

    /** Judul kolom tabel SPK rumah di sheet REKAP. */
    private const KOLOM_REKAP = [
        'SUB-CONT' => 'subcon', 'LOT' => 'lot', 'SPK/ADD' => 'nomor', 'VOL' => 'vol',
        'TYPE BLOK' => 'teks', 'KET' => 'ket', 'TANGGAL SPK' => 'tanggal', 'RENCANA PROGRESS' => 'rencana',
        'MINGGU LALU' => 'lalu',
    ];

    private const BULAN = [
        'JANUARI' => 1, 'FEBRUARI' => 2, 'MARET' => 3, 'APRIL' => 4, 'MEI' => 5, 'JUNI' => 6,
        'JULI' => 7, 'AGUSTUS' => 8, 'SEPTEMBER' => 9, 'OKTOBER' => 10, 'NOVEMBER' => 11, 'DESEMBER' => 12,
    ];

    /**
     * @return array{
     *     unit: list<array{sheet: string, lot: ?int, blok: string, nomor: string, progres: float}>,
     *     tidak_terbaca: list<array{sheet: string, kode: string}>,
     *     sheet_dilewati: list<string>,
     *     spk: list<array{nomor: string, subcon: string, lot: string, vol: ?int, teks: string, blok: list<string>, selesai: bool, tanggal: ?string, sheet: ?string}>,
     *     sheet_tanpa_spk: list<string>
     * }
     */
    public function baca(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class(self::MAKS_BARIS, self::MAKS_KOLOM) implements IReadFilter
        {
            public function __construct(private int $baris, private int $kolom) {}

            /**
             * Tanpa tipe parameter, mengikuti antarmuka IReadFilter versi terpasang.
             *
             * @param  string  $columnAddress
             * @param  int  $row
             * @param  string  $worksheetName
             */
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= $this->baris && Coordinate::columnIndexFromString((string) $columnAddress) <= $this->kolom;
            }
        });

        $hasil = ['unit' => [], 'tidak_terbaca' => [], 'sheet_dilewati' => [], 'spk' => [], 'sheet_tanpa_spk' => []];
        $rekap = [];
        $sheet = [];

        foreach ($reader->listWorksheetNames($path) as $nama) {
            $sheetRekap = preg_match(self::SHEET_REKAP, $nama) === 1;

            if (! $sheetRekap && preg_match(self::SHEET_LAIN, $nama)) {
                continue;
            }

            // Satu sheet per muat, supaya memori tidak menumpuk untuk berkas berpuluh sheet.
            $reader->setLoadSheetsOnly([$nama]);
            $buku = $reader->load($path);
            $ws = $buku->getSheetByName($nama);

            if ($sheetRekap) {
                $rekap[] = ['arsip' => stripos($nama, 'ARSIP') !== false, 'spk' => $this->bacaRekap($ws)];
            } elseif ($isi = $this->bacaSheet($ws, trim($nama))) {
                array_push($hasil['unit'], ...$isi['unit']);
                array_push($hasil['tidak_terbaca'], ...$isi['tidak_terbaca']);
                $sheet[] = ['nama' => trim($nama), 'lot' => self::lotDariNamaSheet($nama), 'blok' => $isi['blok'], 'jumlah' => $isi['jumlah']];
            } else {
                $hasil['sheet_dilewati'][] = trim($nama);
            }

            $buku->disconnectWorksheets();
        }

        // REKAP terbaru didahulukan; ARSIP REKAP melengkapi lot yang sudah tidak tercantum.
        usort($rekap, fn ($a, $b) => $a['arsip'] <=> $b['arsip']);
        $spk = [];
        foreach ($rekap as $r) {
            foreach ($r['spk'] as $s) {
                $spk[self::kunciNomor($s['nomor'])] ??= $s + ['arsip' => $r['arsip']];
            }
        }

        [$hasil['spk'], $hasil['sheet_tanpa_spk']] = $this->cocokkanSheet(array_values($spk), $sheet);

        return $hasil;
    }

    /** Pembaca sel: nilai tersimpan Excel untuk rumus, teks dipangkas. */
    private function pembacaSel(Worksheet $sheet): Closure
    {
        return function (int $kolom, ?int $baris) use ($sheet): mixed {
            if ($baris === null || $kolom < 1) {
                return null;
            }
            $sel = $sheet->getCell([$kolom, $baris]);
            $v = $sel->isFormula() ? $sel->getOldCalculatedValue() : $sel->getValue();

            return is_string($v) ? trim($v) : $v;
        };
    }

    /**
     * @return array{unit: list<array{sheet: string, lot: ?int, blok: string, nomor: string, progres: float}>, tidak_terbaca: list<array{sheet: string, kode: string}>, blok: list<string>, jumlah: int}|null
     */
    private function bacaSheet(Worksheet $sheet, string $nama): ?array
    {
        $maksBaris = min($sheet->getHighestDataRow(), self::MAKS_BARIS);
        $maksKolom = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), self::MAKS_KOLOM);
        $nilai = $this->pembacaSel($sheet);

        [$judul, $kolomBlok] = $this->cariJudul($nilai, $maksKolom);

        if ($judul === null) {
            return null;
        }

        $total = null;
        for ($r = $judul + 1; $r <= $maksBaris && $total === null; $r++) {
            for ($k = 1; $k <= 4; $k++) {
                if (stripos((string) $nilai($k, $r), 'JUMLAH TOTAL') !== false) {
                    $total = $r;
                    break;
                }
            }
        }

        if ($total === null) {
            return null;
        }

        $lot = self::lotDariNamaSheet($nama);
        $hasil = ['unit' => [], 'tidak_terbaca' => [], 'blok' => [], 'jumlah' => 0];

        foreach ($kolomBlok as $k) {
            $blok = strtoupper((string) $nilai($k, $judul + 1));
            $nomor = $nilai($k + 1, $judul + 1);

            if (! preg_match('/^[A-Z]{1,3}$/', $blok) || $nomor === null || $nomor === '') {
                continue;
            }

            $nomor = Rumah::normalNomorUnit(is_numeric($nomor) ? (string) (int) $nomor : $nomor);
            $progres = $this->angkaTotal($nilai, $k, $total);
            $hasil['blok'][] = $blok;
            $hasil['jumlah']++;

            if ($progres === null) {
                $hasil['tidak_terbaca'][] = ['sheet' => $nama, 'kode' => self::kodeTampil("{$blok}-{$nomor}")];

                continue;
            }

            $hasil['unit'][] = ['sheet' => $nama, 'lot' => $lot, 'blok' => $blok, 'nomor' => $nomor, 'progres' => $progres];
        }

        $hasil['blok'] = self::urutUnik($hasil['blok']);

        return $hasil;
    }

    /**
     * Baris judul = baris pertama yang memuat pasangan sel "Blok" | "No." berdampingan.
     *
     * @return array{0: ?int, 1: list<int>} [baris judul, kolom-kolom "Blok"]
     */
    private function cariJudul(callable $nilai, int $maksKolom): array
    {
        for ($r = 1; $r <= self::MAKS_BARIS_JUDUL; $r++) {
            $kolom = [];
            for ($k = 1; $k < $maksKolom; $k++) {
                if (strcasecmp((string) $nilai($k, $r), 'Blok') === 0 && preg_match('/^No\.?$/i', (string) $nilai($k + 1, $r))) {
                    $kolom[] = $k;
                }
            }
            if ($kolom !== []) {
                return [$r, $kolom];
            }
        }

        return [null, []];
    }

    /**
     * Total progres satu unit: di baris JUMLAH TOTAL atau tepat di bawahnya,
     * biasanya di kolom "No.", kadang di kolom "Blok".
     */
    private function angkaTotal(callable $nilai, int $kolomBlok, int $barisTotal): ?float
    {
        foreach ([[$barisTotal, $kolomBlok + 1], [$barisTotal, $kolomBlok], [$barisTotal + 1, $kolomBlok + 1], [$barisTotal + 1, $kolomBlok]] as [$r, $k]) {
            $v = $nilai($k, $r);

            if (is_numeric($v) && (float) $v >= 0 && (float) $v <= 100.5) {
                return min(100.0, round((float) $v, 2));
            }
        }

        return null;
    }

    /**
     * Tabel SPK rumah di sheet REKAP: judulnya baris ber-"NO" di kolom A yang punya
     * kolom "LOT". Tabel SPK infrastruktur di bawahnya tidak punya kolom LOT, jadi
     * pembacaan berhenti di judul tabel berikutnya.
     *
     * @return list<array{nomor: string, subcon: string, lot: string, vol: ?int, teks: string, blok: list<string>, selesai: bool, tanggal: ?string}>
     */
    private function bacaRekap(Worksheet $sheet): array
    {
        $maksBaris = min($sheet->getHighestDataRow(), self::MAKS_BARIS);
        $maksKolom = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), self::MAKS_KOLOM);
        $nilai = $this->pembacaSel($sheet);
        $teks = fn (int $k, int $r) => strtoupper((string) preg_replace('/\s+/', ' ', (string) $nilai($k, $r)));

        $judul = null;
        for ($r = 1; $r <= self::MAKS_BARIS_JUDUL && $judul === null; $r++) {
            if ($teks(1, $r) !== 'NO') {
                continue;
            }
            for ($k = 2; $k <= $maksKolom; $k++) {
                if ($teks($k, $r) === 'LOT') {
                    $judul = $r;
                    break;
                }
            }
        }

        if ($judul === null) {
            return [];
        }

        // Sebagian judul kolom (TANGGAL SPK) ada di baris kedua judul.
        $kolom = [];
        foreach ([$judul, $judul + 1] as $r) {
            for ($k = 1; $k <= $maksKolom; $k++) {
                $nama = self::KOLOM_REKAP[$teks($k, $r)] ?? null;
                if ($nama && ! isset($kolom[$nama])) {
                    $kolom[$nama] = $k;
                }
            }
        }

        if (! isset($kolom['nomor'], $kolom['lot'], $kolom['subcon'])) {
            return [];
        }

        $hasil = [];
        for ($r = $judul + 1; $r <= $maksBaris; $r++) {
            if ($r > $judul + 1 && $teks(1, $r) === 'NO') {
                break;
            }

            $nomor = trim((string) $nilai($kolom['nomor'], $r));
            $lot = strtoupper(trim((string) $nilai($kolom['lot'], $r)));

            if ($lot === '' || ! preg_match('/SPK/i', $nomor)) {
                continue;
            }

            $teksBlok = isset($kolom['teks']) ? trim((string) preg_replace('/\s+/', ' ', (string) $nilai($kolom['teks'], $r))) : '';
            $vol = isset($kolom['vol']) ? $nilai($kolom['vol'], $r) : null;
            $tanggal = isset($kolom['tanggal']) ? $nilai($kolom['tanggal'], $r) : null;

            $hasil[] = [
                'nomor' => $nomor,
                'subcon' => trim((string) preg_replace('/\s+/', ' ', (string) $nilai($kolom['subcon'], $r))),
                'lot' => $lot,
                'vol' => is_numeric($vol) ? (int) $vol : null,
                'teks' => $teksBlok,
                'blok' => self::blokDariTeks($teksBlok),
                'selesai' => isset($kolom['ket']) && stripos((string) $nilai($kolom['ket'], $r), 'selesai') !== false,
                'ket' => isset($kolom['ket']) ? trim((string) $nilai($kolom['ket'], $r)) : '',
                'rencana' => isset($kolom['rencana']) ? self::persenRekap($nilai($kolom['rencana'], $r)) : null,
                'lalu' => isset($kolom['lalu']) ? self::persenRekap($nilai($kolom['lalu'], $r)) : null,
                'tanggal' => self::tanggalSpk($tanggal, $nomor),
            ];
        }

        return $hasil;
    }

    /**
     * Pasangkan tiap sheet progres dengan baris SPK-nya: nomor lot dan kumpulan blok
     * harus sama; bila masih lebih dari satu (Lot 6A dan 6B sama-sama blok AB), yang
     * dipakai jumlah unit, kode lot di nama sheet, lalu nama subkon.
     *
     * @param  list<array<string, mixed>>  $spk
     * @param  list<array{nama: string, lot: ?int, blok: list<string>, jumlah: int}>  $sheet
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function cocokkanSheet(array $spk, array $sheet): array
    {
        $spk = array_map(fn ($s) => $s + ['sheet' => null], $spk);
        $tanpaSpk = [];

        foreach ($sheet as $s) {
            $bebas = array_filter($spk, fn ($p) => $p['sheet'] === null && (int) $p['lot'] === $s['lot']);
            $calon = array_filter($bebas, fn ($p) => $p['blok'] === $s['blok']);

            // Teks blok di REKAP diketik bebas; kalau tidak ada yang persis sama, cukup beririsan dan jumlah unitnya sama.
            if ($calon === []) {
                $calon = array_filter($bebas, fn ($p) => $p['vol'] === $s['jumlah'] && array_intersect($p['blok'], $s['blok']) !== []);
            }

            foreach ([
                fn ($p) => $p['vol'] === $s['jumlah'],
                fn ($p) => preg_match('/lot\s*'.preg_quote($p['lot'], '/').'(?![0-9A-Z])/i', $s['nama']) === 1,
                fn ($p) => stripos($s['nama'], substr(strtok($p['subcon'], ' ') ?: '', 0, 3)) !== false,
            ] as $penyaring) {
                if (count($calon) > 1) {
                    $saring = array_filter($calon, $penyaring);
                    $calon = $saring !== [] ? $saring : $calon;
                }
            }

            if (count($calon) === 1) {
                $spk[array_key_first($calon)]['sheet'] = $s['nama'];
            } else {
                $tanpaSpk[] = $s['nama'];
            }
        }

        return [$spk, $tanpaSpk];
    }

    /**
     * Tanggal SPK dari angka seri Excel — hanya bila bulan & tahunnya cocok dengan
     * nomor SPK ("025/LMI-GA/SPK/VII/2026" = Juli 2026). Di REKAP, tanggal kerap
     * tersalin dari baris lain: SPK bulan VII bertanggal Februari.
     */
    private static function tanggalSpk(mixed $nilai, string $nomor): ?string
    {
        if (! is_numeric($nilai) || (float) $nilai < 40000) {
            return null;
        }

        $tanggal = CarbonImmutable::instance(TanggalExcel::excelToDateTimeObject((float) $nilai));
        $romawi = ['I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6, 'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10, 'XI' => 11, 'XII' => 12];

        if (preg_match('/SPK\/([IVX]+)\/(\d{4})/i', $nomor, $m)
            && (($romawi[strtoupper($m[1])] ?? 0) !== $tanggal->month || (int) $m[2] !== $tanggal->year)) {
            return null;
        }

        return $tanggal->toDateString();
    }

    /** "Ad 17, Bb 01-04 Type Bima" → ["AD", "BB"]. Blok di Grha Aryana berawalan A–D. */
    private static function blokDariTeks(string $teks): array
    {
        preg_match_all('/(?<![A-Z])([A-D][A-G])(?![A-Z])/', strtoupper($teks), $m);

        return self::urutUnik($m[1]);
    }

    /** @param  list<string>  $daftar */
    private static function urutUnik(array $daftar): array
    {
        $daftar = array_values(array_unique($daftar));
        sort($daftar);

        return $daftar;
    }

    private static function kunciNomor(string $nomor): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $nomor));
    }

    /** "Denny Lot 5A Blok(AC&CA)" → 5; "Fatimah Azzahra 1 AA" → 1. */
    public static function lotDariNamaSheet(string $nama): ?int
    {
        if (preg_match('/lot\s*(\d+)/i', $nama, $m) || preg_match('/\b(\d{1,2})\b/', $nama, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    /** "AD-1" → "AD-01", bentuk yang tampil di seluruh ERP. */
    private static function kodeTampil(string $kode): string
    {
        [$blok, $nomor] = explode('-', $kode, 2);

        return $blok.'-'.str_pad($nomor, 2, '0', STR_PAD_LEFT);
    }

    /** "UPDATE 9 DESEMBER 2026 PROGRESS ….xlsx" → 2026-12-09. */
    public static function tanggalDariNamaBerkas(string $nama): ?string
    {
        if (! preg_match('/(\d{1,2})\s+('.implode('|', array_keys(self::BULAN)).')\s+(\d{4})/i', $nama, $m)) {
            return null;
        }

        $bulan = self::BULAN[strtoupper($m[2])];

        return checkdate($bulan, (int) $m[1], (int) $m[3])
            ? CarbonImmutable::create((int) $m[3], $bulan, (int) $m[1])->toDateString()
            : null;
    }

    /** "Lot 5A · Arjuna (30/60)" — tipe diambil dari teks blok sesudah kata "Type". */
    private static function judulSpk(array $spk): string
    {
        $tipe = preg_match('/type\s+(.+)$/i', $spk['teks'], $m) ? trim($m[1]) : '';

        return 'Lot '.$spk['lot'].($tipe !== '' ? ' · '.$tipe : '');
    }

    /** Persen di REKAP tersimpan sebagai pecahan (0,85 = 85%); angka di atas 1,5 dianggap sudah persen. */
    private static function persenRekap(mixed $nilai): ?float
    {
        if (! is_numeric($nilai)) {
            return null;
        }

        return round((float) $nilai <= 1.5 ? (float) $nilai * 100 : (float) $nilai, 2);
    }

    /**
     * Rekap per SPK saat ini: progres = rata-rata progres unitnya di Data Rumah (cara
     * REKAP Excel menghitungnya), rencana & keterangan dari sheet REKAP. Disimpan di
     * setiap unggahan supaya minggu berikutnya punya angka "minggu lalu".
     *
     * @param  array<string, mixed>  $bacaan  hasil baca()
     * @return list<array{spk_id: int, nomor: string, judul: string, lot: string, subcon: string, vol: int, teks: string, progres: ?float, rencana: ?float, lalu_rekap: ?float, ket: ?string, arsip: bool}>
     */
    public function rekapSpk(int $proyekId, array $bacaan): array
    {
        $spk = collect($bacaan['spk'] ?? [])->filter(fn ($s) => $s['sheet'] !== null);
        $model = Spk::with(['units.rumah:id,progres_fisik', 'subcon:id,nama'])
            ->where('proyek_id', $proyekId)
            ->whereIn('nomor', $spk->pluck('nomor'))
            ->get()
            ->keyBy(fn (Spk $m) => self::kunciNomor($m->nomor));

        return $spk->map(function ($s) use ($model) {
            $m = $model->get(self::kunciNomor($s['nomor']));
            if (! $m) {
                return null;
            }
            $progres = $m->units->isEmpty() ? null : round((float) $m->units->avg(fn (SpkUnit $u) => (float) $u->rumah?->progres_fisik), 2);

            return [
                'spk_id' => $m->id, 'nomor' => $m->nomor, 'judul' => $m->judul, 'lot' => $s['lot'],
                'subcon' => $m->subcon?->nama ?? $s['subcon'], 'vol' => $s['vol'] ?? $m->units->count(),
                'teks' => $s['teks'], 'progres' => $progres, 'rencana' => $s['rencana'] ?? null, 'lalu_rekap' => $s['lalu'] ?? null,
                'ket' => ($s['ket'] ?? '') !== '' ? $s['ket'] : null, 'arsip' => (bool) ($s['arsip'] ?? false),
            ];
        })->filter()->values()->all();
    }

    /**
     * Rekap Progress Mingguan satu unggahan, seperti PDF REKAP Admin Teknik: hanya SPK
     * yang tercantum di sheet REKAP minggu itu (lot lama yang tinggal di ARSIP tidak).
     * Minggu lalu = unggahan sebelumnya; kenaikan & deviasi dihitung di sini.
     *
     * @return array{unggahan: ProgresTeknikUnggahan, sebelumnya: ?ProgresTeknikUnggahan, baris: list<array<string, mixed>>, ringkasan: array{rumah: int, spk: int, rata_kenaikan: ?float, per_minggu: ?float}}
     */
    public static function rekapMingguan(ProgresTeknikUnggahan $unggahan): array
    {
        $sebelumnya = $unggahan->sebelumnya();
        $lalu = collect($sebelumnya?->rekap_spk ?? [])->keyBy('spk_id');
        $sebelumnya = $lalu->isEmpty() ? null : $sebelumnya;

        $baris = collect($unggahan->rekap_spk ?? [])
            ->reject(fn ($r) => $r['arsip'])
            ->map(function ($r) use ($lalu) {
                // Tanpa pendahulu yang menyimpan rekap (unggahan pertama, atau SPK baru),
                // pakai kolom "minggu lalu" di REKAP berkas yang sama.
                $progresLalu = $lalu->get($r['spk_id'])['progres'] ?? ($r['lalu_rekap'] ?? null);

                return $r + [
                    'progres_lalu' => $progresLalu,
                    'kenaikan' => $progresLalu !== null && $r['progres'] !== null ? round($r['progres'] - $progresLalu, 2) : null,
                    'deviasi' => $r['rencana'] !== null && $r['progres'] !== null ? round($r['progres'] - $r['rencana'], 2) : null,
                    'keterangan' => $r['ket'] ?? (($r['progres'] ?? 0) >= 100 ? 'Selesai' : 'On Progress'),
                ];
            })->values();

        $kenaikan = $baris->pluck('kenaikan')->filter(fn ($k) => $k !== null);
        $rumah = (int) $baris->sum('vol');
        $rata = $kenaikan->isEmpty() ? null : round($kenaikan->avg(), 2);

        return [
            'unggahan' => $unggahan,
            'sebelumnya' => $sebelumnya,
            'baris' => $baris->all(),
            'ringkasan' => [
                'rumah' => $rumah,
                'spk' => $baris->count(),
                'rata_kenaikan' => $rata,
                // Rumus REKAP Excel: rumah dalam SPK × rata-rata kenaikan mingguan.
                'per_minggu' => $rata === null ? null : round($rumah * $rata / 100, 2),
            ],
        ];
    }

    /**
     * Progres tiap unit dalam SPK yang tercantum di REKAP unggahan ini, dikelompokkan
     * per LOT — pengganti berkas "PROGRES SEMUA UNIT" Admin Teknik. Angka per unit =
     * progres terkini di Data Rumah (total unit itu sendiri), bukan rata-rata LOT
     * seperti di berkas aslinya; rata-rata LOT disertakan di tiap kelompok.
     *
     * SPK yang sudah selesai (di sheet ARSIP REKAP) hanya ikut bila $termasukSelesai —
     * ditandai `selesai` dan diletakkan sesudah SPK yang masih berjalan.
     *
     * @return list<array{lot: string, spk_id: int, nomor: string, subcon: ?string, selesai: bool, rata: ?float, unit: list<array{rumah_id: int, kode: string, tipe: ?string, progres: float}>}>
     */
    public static function progresSemuaUnit(ProgresTeknikUnggahan $unggahan, bool $termasukSelesai = false): array
    {
        $spk = collect($unggahan->rekap_spk ?? [])
            ->when(! $termasukSelesai, fn ($c) => $c->reject(fn ($r) => $r['arsip']))
            ->keyBy('spk_id');

        return SpkUnit::with('rumah:id,blok,nomor_unit,progres_fisik', 'lot:id,nama')
            ->whereIn('spk_id', $spk->keys())
            ->get()
            ->filter(fn (SpkUnit $u) => $u->rumah !== null)
            ->groupBy(fn (SpkUnit $u) => $u->spk_id.'|'.$u->spk_lot_id)
            ->map(function (Collection $isi) use ($spk) {
                $r = $spk[$isi->first()->spk_id];
                $unit = $isi->map(fn (SpkUnit $u) => [
                    'rumah_id' => $u->rumah_id,
                    'kode' => $u->rumah->kode_unit,
                    'tipe' => $u->tipe_nama,
                    'progres' => (float) $u->rumah->progres_fisik,
                ])->sortBy('kode', SORT_NATURAL)->values();

                return [
                    'lot' => trim((string) preg_replace('/^\s*Lot\s*/i', '', (string) $isi->first()->lot?->nama)) ?: (string) $r['lot'],
                    'spk_id' => $r['spk_id'],
                    'nomor' => $r['nomor'],
                    'subcon' => $r['subcon'],
                    'selesai' => (bool) $r['arsip'],
                    'rata' => round((float) $unit->avg('progres'), 2),
                    'unit' => $unit->all(),
                ];
            })
            ->sort(fn ($a, $b) => ($a['selesai'] <=> $b['selesai'])
                ?: strnatcasecmp($a['lot'], $b['lot']) ?: strnatcasecmp($a['nomor'], $b['nomor']))
            ->values()
            ->all();
    }

    /**
     * Cocokkan nama subkon REKAP ke master. Yang sudah ada tidak dibuat kembar:
     * singkatan lama ("FA", "WIN") dan salah ketik ringan ("MUATIARA S MIZAN")
     * dianggap orang yang sama, lalu namanya dirapikan mengikuti REKAP.
     *
     * @param  list<string>  $namaExcel
     * @return array<string, array{nama: string, id: ?int, lama: ?string, aksi: 'sama'|'rapikan'|'baru'}>
     */
    private function petaSubcon(array $namaExcel): array
    {
        $semua = Subcon::orderBy('id')->get(['id', 'nama']);
        $huruf = fn (string $s) => strtoupper((string) preg_replace('/\s+/', ' ', trim($s)));
        $terpakai = [];
        $peta = [];

        foreach ($namaExcel as $nama) {
            $cocok = $semua->first(fn (Subcon $s) => $huruf($s->nama) === $huruf($nama))
                ?? $semua->first(fn (Subcon $s) => mb_strlen(trim($s->nama)) <= 4 && self::singkatanCocok($s->nama, $nama))
                ?? $semua->first(fn (Subcon $s) => min(strlen($huruf($s->nama)), strlen($huruf($nama))) >= 6
                    && levenshtein($huruf($s->nama), $huruf($nama)) <= 2);

            // Dua ejaan di REKAP untuk orang yang sama: yang kedua ikut saja, tidak mengganti nama lagi.
            $aksi = match (true) {
                ! $cocok => 'baru',
                $cocok->nama === $nama, isset($terpakai[$cocok->id]) => 'sama',
                default => 'rapikan',
            };

            if ($cocok) {
                $terpakai[$cocok->id] = true;
            }

            $peta[$nama] = ['nama' => $nama, 'id' => $cocok?->id, 'lama' => $cocok?->nama, 'aksi' => $aksi];
        }

        return $peta;
    }

    /** Apakah singkatan itu wajar untuk nama tersebut? "FA" ← Fatimah Azzahra, "WIN" ← Winarto. */
    private static function singkatanCocok(string $kode, string $nama): bool
    {
        $kode = strtoupper(trim($kode));
        $kata = array_values(array_filter(explode(' ', strtoupper((string) preg_replace('/[^A-Za-z ]/', '', $nama)))));

        if ($kata === []) {
            return false;
        }

        return $kode === implode('', array_map(fn (string $k) => $k[0], $kata))
            || $kode === substr($kata[0], 0, strlen($kode));
    }

    /**
     * Bandingkan isi berkas dengan Data Rumah, master subcon, dan SPK yang sudah tercatat.
     *
     * Unit yang tertulis di dua sheet dengan angka berbeda tidak diperbarui sampai
     * berkasnya dibetulkan — tidak ada cara tahu mana yang benar.
     *
     * @param  array<string, mixed>  $bacaan  hasil baca()
     * @param  Collection<int, Rumah>|null  $rumah  diisi saat menyimpan, dengan baris yang sudah dikunci
     * @return array<string, mixed>
     */
    public function pratinjau(int $proyekId, array $bacaan, ?Collection $rumah = null): array
    {
        $rumah ??= Rumah::with('subcon:id,nama')->where('proyek_id', $proyekId)->get();
        $indeks = $rumah->keyBy(fn (Rumah $r) => strtoupper((string) $r->blok).'-'.Rumah::normalNomorUnit($r->nomor_unit));

        $spkPerSheet = collect($bacaan['spk'] ?? [])->filter(fn ($s) => $s['sheet'] !== null)->keyBy('sheet');
        $subcon = $this->petaSubcon($spkPerSheet->pluck('subcon')->filter()->unique()->values()->all());

        $hasil = [
            'unit' => [], 'ganda' => [], 'tak_dikenal' => [], 'spk' => [], 'spk_tanpa_sheet' => [],
            'subcon' => array_values(array_filter($subcon, fn ($s) => $s['aksi'] !== 'sama')),
            'tidak_terbaca' => $bacaan['tidak_terbaca'] ?? [],
            'sheet_dilewati' => $bacaan['sheet_dilewati'] ?? [],
            'sheet_tanpa_spk' => $bacaan['sheet_tanpa_spk'] ?? [],
            'jumlah' => [
                'naik' => 0, 'turun' => 0, 'sama' => 0, 'lot' => 0, 'subcon' => 0, 'diperbarui' => 0,
                'spk_baru' => 0, 'spk_berubah' => 0,
                'subcon_baru' => count(array_filter($subcon, fn ($s) => $s['aksi'] === 'baru')),
                'subcon_rapikan' => count(array_filter($subcon, fn ($s) => $s['aksi'] === 'rapikan')),
            ],
        ];
        $rumahGanda = [];

        foreach (collect($bacaan['unit'])->groupBy(fn ($u) => $u['blok'].'-'.$u['nomor']) as $kode => $kelompok) {
            if ($kelompok->unique(fn ($u) => $u['progres'].'|'.$u['lot'])->count() > 1) {
                $hasil['ganda'][] = [
                    'kode' => self::kodeTampil($kode),
                    'isi' => $kelompok->map(fn ($u) => ['sheet' => $u['sheet'], 'progres' => (float) $u['progres'], 'lot' => $u['lot']])->values()->all(),
                ];
                if ($r = $indeks->get($kode)) {
                    $rumahGanda[] = $r->id;
                }

                continue;
            }

            $u = $kelompok->first();
            $r = $indeks->get($kode);

            if (! $r) {
                $hasil['tak_dikenal'][] = ['kode' => self::kodeTampil($kode), 'sheet' => $u['sheet'], 'progres' => (float) $u['progres']];

                continue;
            }

            $lama = round((float) $r->progres_fisik, 2);
            $baru = round((float) $u['progres'], 2);
            $lotBaru = $u['lot'] ?? $r->lot;
            $ubahLot = $lotBaru !== null && $lotBaru !== $r->lot;
            $subconExcel = $spkPerSheet->get($u['sheet'])['subcon'] ?? null;
            $subconBaru = $subconExcel !== null ? $subcon[$subconExcel] : null;
            $ubahSubcon = $subconBaru !== null && ($subconBaru['id'] === null || $subconBaru['id'] !== $r->subcon_id);

            $hasil['unit'][] = [
                'kode' => self::kodeTampil($kode), 'rumah_id' => $r->id, 'sheet' => $u['sheet'],
                'progres_lama' => $lama, 'progres_baru' => $baru,
                'lot_lama' => $r->lot, 'lot_baru' => $lotBaru,
                'subcon_lama' => $r->subcon?->nama, 'subcon_baru' => $subconExcel ?? $r->subcon?->nama,
                'ubah_progres' => $baru !== $lama, 'ubah_lot' => $ubahLot, 'ubah_subcon' => $ubahSubcon,
            ];

            $hasil['jumlah'][$baru > $lama ? 'naik' : ($baru < $lama ? 'turun' : 'sama')]++;
            $hasil['jumlah']['lot'] += $ubahLot ? 1 : 0;
            $hasil['jumlah']['subcon'] += $ubahSubcon ? 1 : 0;
            $hasil['jumlah']['diperbarui'] += ($baru !== $lama || $ubahLot || $ubahSubcon) ? 1 : 0;
        }

        usort($hasil['unit'], fn ($a, $b) => strnatcmp($a['kode'], $b['kode']));

        $this->pratinjauSpk($proyekId, $bacaan, $hasil, $subcon, $rumahGanda);

        $j = $hasil['jumlah'];
        $hasil['jumlah']['perubahan'] = $j['diperbarui'] + $j['spk_baru'] + $j['spk_berubah'] + $j['subcon_baru'] + $j['subcon_rapikan'];

        return $hasil;
    }

    /**
     * SPK yang akan dicatat atau disesuaikan. Unitnya = unit sheet yang dikenal di
     * Data Rumah; unit ganda tidak ditambahkan dan tidak dikeluarkan.
     *
     * @param  array<string, mixed>  $hasil
     * @param  array<string, array<string, mixed>>  $subcon
     * @param  list<int>  $rumahGanda
     */
    private function pratinjauSpk(int $proyekId, array $bacaan, array &$hasil, array $subcon, array $rumahGanda): void
    {
        $spk = collect($bacaan['spk'] ?? []);
        $ada = Spk::with(['units:id,spk_id,rumah_id', 'subcon:id,nama'])
            ->where('proyek_id', $proyekId)
            ->whereIn('nomor', $spk->pluck('nomor'))
            ->get()
            ->keyBy(fn (Spk $s) => self::kunciNomor($s->nomor));
        $unitPerSheet = collect($hasil['unit'])->groupBy('sheet');

        foreach ($spk as $p) {
            if ($p['sheet'] === null) {
                $hasil['spk_tanpa_sheet'][] = ['nomor' => $p['nomor'], 'subcon' => $p['subcon'], 'lot' => $p['lot']];

                continue;
            }

            $unit = $unitPerSheet->get($p['sheet'], collect());
            $target = $unit->pluck('rumah_id')->all();
            $status = $p['selesai'] ? 'selesai' : 'terbit';
            $lama = $ada->get(self::kunciNomor($p['nomor']));
            $perubahan = [];

            if ($lama && $lama->sumber !== Spk::SUMBER_EXCEL) {
                $keadaan = 'dilewati';
                $perubahan[] = __('Dibuat lewat ERP, tidak ditimpa');
            } elseif ($lama) {
                $idSubcon = $subcon[$p['subcon']]['id'] ?? null;
                if ($idSubcon === null || $idSubcon !== $lama->subcon_id) {
                    $perubahan[] = __('Subcon :lama → :baru', ['lama' => $lama->subcon?->nama ?? '—', 'baru' => $p['subcon']]);
                }
                if ($lama->status !== $status) {
                    $perubahan[] = __('Status :lama → :baru', ['lama' => $lama->labelStatus(), 'baru' => Spk::LABEL_STATUS[$status]]);
                }
                if ($p['tanggal'] && $lama->tanggal_spk?->toDateString() !== $p['tanggal']) {
                    $perubahan[] = __('Tanggal SPK');
                }
                $sekarang = $lama->units->pluck('rumah_id');
                $masuk = collect($target)->diff($sekarang)->count();
                $keluar = $sekarang->diff($target)->diff($rumahGanda)->count();
                if ($masuk > 0) {
                    $perubahan[] = __(':n unit masuk', ['n' => $masuk]);
                }
                if ($keluar > 0) {
                    $perubahan[] = __(':n unit keluar', ['n' => $keluar]);
                }
                $keadaan = $perubahan === [] ? 'sama' : 'berubah';
            } else {
                $keadaan = 'baru';
            }

            $hasil['spk'][] = [
                'nomor' => $p['nomor'], 'judul' => self::judulSpk($p), 'lot' => $p['lot'], 'subcon' => $p['subcon'],
                'status' => $status, 'tanggal' => $p['tanggal'], 'sheet' => $p['sheet'],
                'unit' => $unit->pluck('kode')->all(), 'rumah_id' => $target,
                'spk_id' => $lama?->id, 'keadaan' => $keadaan, 'perubahan' => $perubahan,
            ];

            $hasil['jumlah']['spk_baru'] += $keadaan === 'baru' ? 1 : 0;
            $hasil['jumlah']['spk_berubah'] += $keadaan === 'berubah' ? 1 : 0;
        }

        $hasil['rumah_ganda'] = $rumahGanda;
    }

    /**
     * Tulis semuanya dalam satu transaksi: master subcon, progres/LOT/subcon per unit
     * (dengan riwayat progres), SPK beserta unitnya, lalu jejak unggahan.
     *
     * Baris rumah dikunci selama penulisan supaya isian Admin Teknik di menu Data Rumah
     * pada saat yang sama tidak tertimpa diam-diam oleh angka pratinjau yang sudah basi.
     *
     * @param  array<string, mixed>  $bacaan  hasil baca()
     */
    public function simpan(int $proyekId, array $bacaan, string $tanggalProgres, string $namaBerkas, ?string $pathBerkas, ?int $userId): ProgresTeknikUnggahan
    {
        return DB::transaction(function () use ($proyekId, $bacaan, $tanggalProgres, $namaBerkas, $pathBerkas, $userId) {
            $rumah = Rumah::with('subcon:id,nama', 'tipeRumah:id,nama_tipe')->where('proyek_id', $proyekId)->lockForUpdate()->get();
            $hasil = $this->pratinjau($proyekId, $bacaan, $rumah);
            $perId = $rumah->keyBy('id');

            $idSubcon = $this->simpanSubcon($hasil['subcon'], $bacaan);
            $this->simpanUnit($hasil['unit'], $perId, $idSubcon, $tanggalProgres, $userId);
            $this->simpanSpk($proyekId, $hasil['spk'], $hasil['rumah_ganda'], $perId, $idSubcon, $userId);

            return ProgresTeknikUnggahan::create([
                'proyek_id' => $proyekId,
                'tanggal_progres' => $tanggalProgres,
                'nama_berkas' => $namaBerkas,
                'path_berkas' => $pathBerkas,
                'jumlah_unit' => count($hasil['unit']),
                'jumlah_diperbarui' => $hasil['jumlah']['diperbarui'],
                'ringkasan' => $hasil['jumlah'],
                'rekap_spk' => $this->rekapSpk($proyekId, $bacaan),
                'dilewati' => array_filter([
                    'ganda' => $hasil['ganda'],
                    'tak_dikenal' => $hasil['tak_dikenal'],
                    'tidak_terbaca' => $hasil['tidak_terbaca'],
                    'spk_tanpa_sheet' => $hasil['spk_tanpa_sheet'],
                ]),
                'uploaded_by_user_id' => $userId,
            ]);
        });
    }

    /**
     * @param  list<array{nama: string, id: ?int, aksi: string}>  $berubah  subcon baru / dirapikan
     * @return array<string, int> nama di REKAP → id subcon
     */
    private function simpanSubcon(array $berubah, array $bacaan): array
    {
        foreach ($berubah as $s) {
            if ($s['aksi'] === 'baru') {
                Subcon::create(['nama' => $s['nama'], 'is_aktif' => true]);
            } elseif ($s['aksi'] === 'rapikan') {
                Subcon::whereKey($s['id'])->update(['nama' => $s['nama']]);
            }
        }

        // Peta lengkap dibaca ulang sesudah penulisan, termasuk yang namanya sudah sama sejak awal.
        $nama = collect($bacaan['spk'] ?? [])->where('sheet', '!=', null)->pluck('subcon')->filter()->unique()->values()->all();

        return collect($this->petaSubcon($nama))->map(fn ($s) => $s['id'])->filter()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $unit
     * @param  Collection<int, Rumah>  $perId
     * @param  array<string, int>  $idSubcon
     */
    private function simpanUnit(array $unit, Collection $perId, array $idSubcon, string $tanggalProgres, ?int $userId): void
    {
        $catatan = __('Unggah progres Teknik per :tanggal', [
            'tanggal' => CarbonImmutable::parse($tanggalProgres)->format('d/m/Y'),
        ]);

        foreach ($unit as $u) {
            if (! $u['ubah_progres'] && ! $u['ubah_lot'] && ! $u['ubah_subcon']) {
                continue;
            }

            $r = $perId[$u['rumah_id']];
            $r->update([
                'progres_fisik' => $u['progres_baru'],
                'lot' => $u['lot_baru'],
                'subcon_id' => $u['ubah_subcon'] ? ($idSubcon[$u['subcon_baru']] ?? $r->subcon_id) : $r->subcon_id,
                'progres_updated_by_user_id' => $userId,
            ]);

            if ($u['ubah_progres']) {
                RumahProgresLog::create([
                    'rumah_id' => $u['rumah_id'],
                    'progres_dari' => $u['progres_lama'],
                    'progres_ke' => $u['progres_baru'],
                    'catatan' => "{$catatan} · {$u['sheet']}",
                    'updated_by_user_id' => $userId,
                    'created_at' => now(),
                ]);
            }
        }
    }

    /**
     * Catat atau sesuaikan SPK asal Excel. Unit yang pindah dari SPK Excel lain
     * dilepas dari sana dulu, supaya satu unit hanya dipegang satu SPK. Unit yang
     * sudah punya checklist pengawas tidak pernah dilepas.
     *
     * @param  list<array<string, mixed>>  $spk
     * @param  list<int>  $rumahGanda
     * @param  Collection<int, Rumah>  $perId
     * @param  array<string, int>  $idSubcon
     */
    private function simpanSpk(int $proyekId, array $spk, array $rumahGanda, Collection $perId, array $idSubcon, ?int $userId): void
    {
        foreach ($spk as $p) {
            if (! in_array($p['keadaan'], ['baru', 'berubah'], true)) {
                continue;
            }

            $model = $p['spk_id']
                ? Spk::lockForUpdate()->findOrFail($p['spk_id'])
                : new Spk([
                    'proyek_id' => $proyekId, 'nomor' => $p['nomor'], 'jenis' => 'rumah',
                    'sumber' => Spk::SUMBER_EXCEL, 'created_by_user_id' => $userId,
                ]);

            $model->fill([
                'judul' => $p['judul'],
                'subcon_id' => $idSubcon[$p['subcon']] ?? $model->subcon_id,
                'status' => $p['status'],
                'tanggal_spk' => $p['tanggal'] ?? $model->tanggal_spk,
            ])->save();

            $lot = SpkLot::firstOrCreate(['spk_id' => $model->id, 'nama' => 'Lot '.$p['lot']]);
            $target = collect($p['rumah_id']);

            SpkUnit::whereIn('rumah_id', $target)
                ->where('spk_id', '!=', $model->id)
                ->whereHas('spk', fn ($q) => $q->where('sumber', Spk::SUMBER_EXCEL))
                ->whereDoesntHave('tahapan')
                ->delete();

            SpkUnit::where('spk_id', $model->id)
                ->whereNotIn('rumah_id', $target->merge($rumahGanda)->all())
                ->whereDoesntHave('tahapan')
                ->delete();

            $sudah = SpkUnit::where('spk_id', $model->id)->pluck('rumah_id');

            foreach ($target->diff($sudah) as $rumahId) {
                $r = $perId[$rumahId];
                SpkUnit::create([
                    'spk_id' => $model->id, 'spk_lot_id' => $lot->id, 'rumah_id' => $r->id,
                    'tipe_rumah_id' => $r->tipe_rumah_id, 'tipe_nama' => $r->tipeRumah?->nama_tipe,
                ]);
            }
        }
    }
}
