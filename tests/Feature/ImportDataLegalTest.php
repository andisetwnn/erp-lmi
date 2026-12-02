<?php

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sertifikat;
use App\Models\Master\TipeRumah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/**
 * Impor Excel data legal tim legal (2 Des 2026): dicocokkan per nomor unit,
 * unit di luar master dilewati, isian ERP yang sudah ada tidak ditimpa.
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    foreach (['1', '2', '3', '4'] as $nomor) {
        Rumah::create(['proyek_id' => $this->proyek->id, 'tipe_rumah_id' => $tipe->id,
            'blok' => 'LG', 'nomor_unit' => $nomor, 'status' => 'available']);
    }

    $this->berkas = excelLegalTiruan([
        // Unit lengkap sampai balik nama, sertifikatnya dua bidang.
        ['C' => 'LG01', 'D' => '30/60', 'E' => '10.10.000172345.0', 'F' => 10, 'G' => '10.10.000172296.0', 'H' => 50,
            'I' => 'SK-PBG-320111-11032026-001', 'J' => '11-03-2026', 'K' => '32.03.220.001.011-0840',
            'B' => 'BUDI LEGAL', 'L' => '11-06-2026', 'M' => 'BSN FATMAWATI', 'N' => '33', 'O' => '11-06-2026',
            'P' => '589/2026', 'Q' => '14-09-2026', 'R' => 'R ARS', 'S' => '10.10.000172345.0', 'T' => 'ED2/JB/07-10-2026',
            'U' => 2, 'V' => 'ROYA NO.141'],
        // Sudah punya NIB berbeda di ERP: tidak ditimpa, isian lain tetap masuk.
        ['C' => 'LG02', 'D' => '30/60', 'E' => '10.10.000999999.0', 'F' => 60, 'I' => 'SK-PBG-320111-11032026-001', 'J' => '11-03-2026'],
        // Bidang lama sebelum digabung: dua NIB, luas ditulis "28+32". "…" berarti kosong.
        ['C' => 'LG03', 'D' => '30/60', 'E' => '10.10.000158520.0', 'F' => 60, 'G' => '10.10.000144432.0+10.10.000144454.0', 'H' => '28+32', 'K' => '…'],
        // Luas sertifikat 1 m² kurang dari tipe di master.
        ['C' => 'LG04', 'D' => '30/60', 'E' => '10.10.000144500.0', 'F' => 38, 'G' => '10.10.000172377.0', 'H' => '10+11'],
        // Belum ada di master ERP.
        ['C' => 'LG09', 'D' => '30/60', 'I' => 'SK-PBG-320111-11032026-001'],
    ]);

    Sertifikat::create(['rumah_id' => Rumah::where('blok', 'LG')->where('nomor_unit', '2')->value('id'), 'nib' => 'NIB-ERP']);
});

afterEach(function () {
    @unlink($this->berkas);
});

/** @param  list<array<string, mixed>>  $baris */
function excelLegalTiruan(array $baris): string
{
    $buku = new Spreadsheet;
    $sheet = $buku->getActiveSheet();
    $sheet->setCellValue('B1', 'DATA PERUMAHAN GRHA ARYANA');
    foreach (['A2' => 'NO', 'B2' => 'NAMA KONSUMEN', 'C2' => 'BLOK', 'D2' => 'TYPE', 'E2' => 'SHGB I', 'G2' => 'SHGB II',
        'I2' => 'IMB/P B G  PECAHAN', 'K2' => 'SPPT PBB', 'L2' => 'AKAD', 'M2' => 'BANK', 'N2' => 'PPJB', 'P2' => 'AJB',
        'R2' => 'NOT', 'S2' => 'BALIK NAMA STP ELEKTRONIK', 'U2' => 'LOT', 'V2' => 'KETERANGAN'] as $sel => $judul) {
        $sheet->setCellValue($sel, $judul);
    }
    foreach ($baris as $i => $isi) {
        foreach ($isi as $kolom => $nilai) {
            // Seperti berkas aslinya, nomor dan tanggal tersimpan sebagai teks.
            $sheet->setCellValueExplicit($kolom.(5 + $i), $nilai, is_string($nilai) ? 's' : 'n');
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'legal').'.xlsx';
    (new Xlsx($buku))->save($path);

    return $path;
}

function legalUnit(string $nomor): ?Sertifikat
{
    return Sertifikat::where('rumah_id', Rumah::where('blok', 'LG')->where('nomor_unit', $nomor)->value('id'))->first();
}

it('tidak menyimpan apa pun saat dry-run', function () {
    $this->artisan('import:data-legal', ['berkas' => $this->berkas, '--proyek' => $this->proyek->id, '--dry-run' => true])
        ->expectsOutputToContain('Unit diperbarui : 4')
        ->assertSuccessful();

    expect(legalUnit('1'))->toBeNull()
        ->and(legalUnit('2')->pbg_nomor)->toBeNull();
});

it('mengimpor enam tahap dokumen per nomor unit', function () {
    $this->artisan('import:data-legal', ['berkas' => $this->berkas, '--proyek' => $this->proyek->id])
        ->expectsOutputToContain('Unit di Excel yang belum ada di master ERP (dilewati): 1')
        ->expectsOutputToContain('LG09')
        ->expectsOutputToContain('Luas sertifikat beda dengan master tipe rumah: 1')
        ->expectsOutputToContain('LG-04: sertifikat 38 + 21 m²')
        ->assertSuccessful();

    $s = legalUnit('1');

    expect($s->pbg_nomor)->toBe('SK-PBG-320111-11032026-001')
        ->and($s->pbg_tanggal->toDateString())->toBe('2026-03-11')
        ->and($s->nib)->toBe('10.10.000172345.0')
        ->and((float) $s->luas_sertifikat)->toBe(10.0)
        ->and($s->nib_2)->toBe('10.10.000172296.0')
        ->and((float) $s->luas_sertifikat_2)->toBe(50.0)
        ->and($s->nop_pbb)->toBe('32.03.220.001.011-0840')
        ->and($s->ppjb_nomor)->toBe('33')
        ->and($s->ppat)->toBe('R ARS')
        ->and($s->ajb_nomor)->toBe('589/2026')
        ->and($s->ajb_tanggal->toDateString())->toBe('2026-09-14')
        ->and($s->balik_nama_tanggal->toDateString())->toBe('2026-10-07')
        ->and($s->balik_nama_kode)->toBe('ED2/JB')
        ->and($s->catatan)->toBe('ROYA NO.141')
        ->and(Activity::where('event', 'legal.diimpor')->count())->toBe(1);
});

it('tidak menimpa isian ERP yang sudah ada dan melaporkan bedanya', function () {
    $this->artisan('import:data-legal', ['berkas' => $this->berkas, '--proyek' => $this->proyek->id])
        ->expectsOutputToContain('LG-02 NIB: ERP=NIB-ERP Excel=10.10.000999999.0')
        ->assertSuccessful();

    $s = legalUnit('2');

    expect($s->nib)->toBe('NIB-ERP')
        ->and($s->pbg_nomor)->toBe('SK-PBG-320111-11032026-001')
        ->and((float) $s->luas_sertifikat)->toBe(60.0);
});

it('menyimpan bidang kedua yang ditulis dua NIB dan luas berjumlah', function () {
    $this->artisan('import:data-legal', ['berkas' => $this->berkas, '--proyek' => $this->proyek->id])->assertSuccessful();

    $s = legalUnit('3');

    expect($s->nib_2)->toBe('10.10.000144432.0+10.10.000144454.0')
        ->and((float) $s->luas_sertifikat_2)->toBe(60.0)
        ->and($s->nop_pbb)->toBeNull();
});

it('menolak berkas yang bukan Excel data legal', function () {
    $lain = tempnam(sys_get_temp_dir(), 'lain').'.xlsx';
    (new Xlsx(new Spreadsheet))->save($lain);

    $this->artisan('import:data-legal', ['berkas' => $lain, '--proyek' => $this->proyek->id])
        ->expectsOutputToContain('Bukan Excel data legal')
        ->assertFailed();

    @unlink($lain);
});
