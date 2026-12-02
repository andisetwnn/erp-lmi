<?php

namespace App\Console\Commands\Import;

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sertifikat;
use App\Support\BusinessActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as TanggalExcel;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Impor Excel data legal tim legal ("DATA PERUM ...") ke Data Legal per unit.
 *
 * Dicocokkan per nomor unit; unit yang belum ada di master ERP dilewati dan
 * dilaporkan. Isian yang sudah terisi di ERP tidak ditimpa — kalau beda,
 * dilaporkan sebagai selisih. Tanggal akad dan nama konsumen tidak diimpor
 * (ERP yang jadi acuan), hanya dibandingkan supaya selisihnya bisa dicek tim.
 */
class ImportDataLegalCommand extends Command
{
    protected $signature = 'import:data-legal
        {berkas : Path Excel data legal}
        {--proyek= : ID proyek (bawaan: satu-satunya proyek)}
        {--dry-run : Tampilkan rencana tanpa menyimpan}';

    protected $description = 'Impor Excel data legal (PBG, sertifikat, NOP, PPJB, AJB, balik nama) per nomor unit';

    /** Baris pertama data; baris 2–3 judul kolom, baris 4 nama perusahaan. */
    private const BARIS_AWAL = 5;

    /** Judul kolom yang wajib ada supaya berkas yang salah tidak ikut terbaca. */
    private const JUDUL = ['C2' => 'BLOK', 'E2' => 'SHGB I', 'I2' => 'IMB', 'P2' => 'AJB', 'S2' => 'BALIK NAMA'];

    public function handle(): int
    {
        $path = (string) $this->argument('berkas');

        if (! is_file($path)) {
            $this->error("Berkas tidak ditemukan: {$path}");

            return self::FAILURE;
        }

        $proyek = $this->option('proyek') ? Proyek::find($this->option('proyek')) : (Proyek::count() === 1 ? Proyek::first() : null);

        if (! $proyek) {
            $this->error('Sebutkan proyeknya dengan --proyek=ID.');

            return self::FAILURE;
        }

        $sheet = IOFactory::load($path)->getSheet(0);

        foreach (self::JUDUL as $sel => $judul) {
            if (! str_contains(strtoupper((string) $sheet->getCell($sel)->getValue()), $judul)) {
                $this->error("Bukan Excel data legal: sel {$sel} seharusnya berjudul {$judul}.");

                return self::FAILURE;
            }
        }

        $rumah = Rumah::with(['tipeRumah:id,luas_tanah', 'sertifikat', 'sprAktif.prospectCustomer:id,nama_lengkap'])
            ->where('proyek_id', $proyek->id)->get()
            ->keyBy(fn (Rumah $r) => strtoupper($r->blok).'-'.(int) $r->nomor_unit);

        $dry = (bool) $this->option('dry-run');
        $this->info('IMPOR DATA LEGAL'.($dry ? ' — DRY-RUN, tidak menyimpan' : ''));
        $this->line("Proyek : {$proyek->nama_proyek}");
        $this->line('Berkas : '.basename($path));
        $this->newLine();

        $terisi = array_fill_keys(array_keys(self::peta()), 0);
        $diperbarui = 0;
        $tanpaMaster = [];
        $bentrok = [];
        $namaBeda = [];
        $akadBeda = [];
        $luasBeda = [];

        DB::beginTransaction();

        for ($r = self::BARIS_AWAL; $r <= $sheet->getHighestDataRow(); $r++) {
            $kodeExcel = $this->teks($sheet, 'C', $r);

            if ($kodeExcel === null) {
                continue;
            }

            if (! preg_match('/^([A-Z]+)\s*-?\s*0*(\d+)$/i', $kodeExcel, $m) || ! ($unit = $rumah[strtoupper($m[1]).'-'.(int) $m[2]] ?? null)) {
                $tanpaMaster[] = $kodeExcel;

                continue;
            }

            $baris = $this->bacaBaris($sheet, $r);
            $s = $unit->sertifikat ?? new Sertifikat(['rumah_id' => $unit->id]);
            $isi = [];

            foreach ($baris as $kolom => $nilai) {
                if ($nilai === null) {
                    continue;
                }

                $lama = $s->getAttribute($kolom);
                $lamaTeks = $lama instanceof \DateTimeInterface ? $lama->format('Y-m-d') : ($lama === null ? null : (string) $lama);
                $baruTeks = $nilai instanceof \DateTimeInterface ? $nilai->format('Y-m-d') : (string) $nilai;

                if ($lamaTeks === null || $lamaTeks === '') {
                    $isi[$kolom] = $nilai;
                    $terisi[$kolom]++;
                } elseif (is_numeric($lamaTeks) && is_numeric($baruTeks) ? (float) $lamaTeks !== (float) $baruTeks : $lamaTeks !== $baruTeks) {
                    $bentrok[] = "{$unit->kode_unit} ".self::peta()[$kolom].": ERP={$lamaTeks} Excel={$baruTeks}";
                }
            }

            if ($isi !== []) {
                $diperbarui++;

                if (! $dry) {
                    $s->fill($isi)->save();
                }
            }

            // Pembanding saja — luas tanah, nama, dan tanggal akad tetap ikut ERP.
            $luasTipe = (float) $unit->tipeRumah?->luas_tanah;

            if ((new Sertifikat(['luas_sertifikat' => $baris['luas_sertifikat'], 'luas_sertifikat_2' => $baris['luas_sertifikat_2']]))->luasBeda($luasTipe)) {
                $luasBeda[] = "{$unit->kode_unit}: sertifikat ".$baris['luas_sertifikat'].($baris['luas_sertifikat_2'] !== null ? ' + '.$baris['luas_sertifikat_2'] : '')." m² — master {$luasTipe} m²";
            }

            $namaExcel = $this->teks($sheet, 'B', $r);
            $namaErp = $unit->sprAktif?->prospectCustomer?->nama_lengkap;

            if ($namaExcel && $namaErp && $this->hurufSaja($namaExcel) !== $this->hurufSaja($namaErp)) {
                $namaBeda[] = "{$unit->kode_unit}: Excel '{$namaExcel}' — ERP '{$namaErp}'";
            }

            $akadExcel = $this->tanggal($sheet->getCell('L'.$r));
            $akadErp = $unit->sprAktif?->tgl_akad;

            if ($akadExcel && $akadErp?->format('Y-m-d') !== $akadExcel->format('Y-m-d')) {
                $akadBeda[] = "{$unit->kode_unit}: Excel {$akadExcel->format('d/m/Y')} — ERP ".($akadErp?->format('d/m/Y') ?? 'belum akad');
            }
        }

        if ($dry) {
            DB::rollBack();
        } else {
            BusinessActivityLogger::dataLegalDiimpor($diperbarui, basename($path));
            DB::commit();
        }

        $this->line("Unit diperbarui : {$diperbarui}");
        foreach ($terisi as $kolom => $jumlah) {
            $this->line(sprintf('  %-22s %d', self::peta()[$kolom], $jumlah));
        }

        $this->daftar('Unit di Excel yang belum ada di master ERP (dilewati)', $tanpaMaster);
        $this->daftar('Isian ERP yang beda dengan Excel (tidak ditimpa)', $bentrok);
        $this->daftar('Luas sertifikat beda dengan master tipe rumah', $luasBeda);
        $this->daftar('Nama konsumen beda (ERP tetap)', $namaBeda);
        $this->daftar('Tanggal akad beda (ERP tetap)', $akadBeda);

        $this->newLine();
        $this->info($dry ? 'Dry-run selesai — belum ada yang disimpan.' : 'Impor selesai.');

        return self::SUCCESS;
    }

    /**
     * Kolom data legal => judul untuk laporan.
     *
     * @return array<string, string>
     */
    private static function peta(): array
    {
        return [
            'pbg_nomor' => 'No. PBG', 'pbg_tanggal' => 'Tanggal PBG',
            'nib' => 'NIB', 'luas_sertifikat' => 'Luas di sertifikat',
            'nib_2' => 'NIB bidang kedua', 'luas_sertifikat_2' => 'Luas bidang kedua di sertifikat',
            'nop_pbb' => 'NOP PBB', 'ppjb_nomor' => 'No. PPJB', 'ppat' => 'Notaris/PPAT',
            'ajb_nomor' => 'No. AJB', 'ajb_tanggal' => 'Tanggal AJB',
            'balik_nama_tanggal' => 'Tanggal balik nama', 'balik_nama_kode' => 'Kode balik nama',
            'catatan' => 'Catatan',
        ];
    }

    /** @return array<string, mixed> */
    private function bacaBaris(Worksheet $sheet, int $r): array
    {
        // Kolom T berisi "ED2/JB/07-10-2026": kode di depan, tanggal balik nama di belakang.
        $balikNama = $this->teks($sheet, 'T', $r);
        $kodeBalikNama = $balikNama !== null && preg_match('#^(.*?)/?\d{1,2}-\d{1,2}-\d{4}$#', $balikNama, $m) ? (trim($m[1], '/ ') ?: null) : null;

        return [
            'pbg_nomor' => $this->teks($sheet, 'I', $r),
            'pbg_tanggal' => $this->tanggal($sheet->getCell('J'.$r)),
            'nib' => $this->teks($sheet, 'E', $r),
            'luas_sertifikat' => $this->angka($sheet, 'F', $r),
            'nib_2' => $this->teks($sheet, 'G', $r),
            // Bidang kedua kadang dua bidang sekaligus: NIB "A+B" dan luas "28+32" (disimpan jumlahnya).
            'luas_sertifikat_2' => $this->angka($sheet, 'H', $r),
            'nop_pbb' => $this->teks($sheet, 'K', $r),
            'ppjb_nomor' => $this->teks($sheet, 'N', $r),
            'ppat' => $this->teks($sheet, 'R', $r),
            'ajb_nomor' => $this->teks($sheet, 'P', $r),
            'ajb_tanggal' => $this->tanggal($sheet->getCell('Q'.$r)),
            'balik_nama_tanggal' => $this->tanggal($sheet->getCell('T'.$r)),
            'balik_nama_kode' => $kodeBalikNama,
            'catatan' => $this->teks($sheet, 'V', $r),
        ];
    }

    private function nilai(Cell $sel): mixed
    {
        return $sel->isFormula() ? $sel->getOldCalculatedValue() : $sel->getValue();
    }

    private function teks(Worksheet $sheet, string $kolom, int $r): ?string
    {
        $v = $this->nilai($sheet->getCell($kolom.$r));
        $v = is_float($v) && floor($v) === $v ? (string) (int) $v : trim((string) $v);

        // "…" dipakai di berkasnya sebagai tanda belum ada isinya.
        return $v !== '' && trim($v, '.… ') !== '' ? preg_replace('/\s+/', ' ', $v) : null;
    }

    private function angka(Worksheet $sheet, string $kolom, int $r): ?float
    {
        $v = $this->nilai($sheet->getCell($kolom.$r));

        if (is_string($v) && preg_match('/^\s*\d+([.,]\d+)?(\s*\+\s*\d+([.,]\d+)?)+\s*$/', $v)) {
            $v = array_sum(array_map(fn ($bagian) => (float) str_replace(',', '.', trim($bagian)), explode('+', $v)));
        } elseif (is_string($v)) {
            $v = str_replace(',', '.', trim($v));
        }

        return is_numeric($v) ? round((float) $v, 2) : null;
    }

    /** Tanggal diketik sebagai teks "dd-mm-yyyy" (bisa diawali kode), atau angka seri Excel. */
    private function tanggal(Cell $sel): ?CarbonImmutable
    {
        $v = $this->nilai($sel);

        if (is_numeric($v) && $v > 20000 && $v < 80000) {
            return CarbonImmutable::instance(TanggalExcel::excelToDateTimeObject((float) $v))->startOfDay();
        }

        if (is_string($v) && preg_match('#(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})\s*$#', trim($v), $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1]);
        }

        return null;
    }

    private function hurufSaja(string $teks): string
    {
        return preg_replace('/[^A-Z]/', '', strtoupper($teks));
    }

    /** @param  list<string>  $isi */
    private function daftar(string $judul, array $isi): void
    {
        $this->newLine();
        $this->line("{$judul}: ".count($isi));

        foreach ($isi as $baris) {
            $this->line("  {$baris}");
        }
    }
}
