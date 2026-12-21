<?php

use App\Exports\ProgresSemuaUnitExport;
use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\RumahProgresLog;
use App\Models\Master\Subcon;
use App\Models\Master\TipeRumah;
use App\Models\Teknik\Spk;
use App\Models\User;
use App\Services\ProgresTeknikService;
use App\Support\ProyekAktif;
use Database\Seeders\ProyekSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\TipeRumahSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as PenulisXlsx;

uses(RefreshDatabase::class);

/**
 * Excel progres mingguan Admin Teknik (10 Des 2026): satu sheet per SPK subkon,
 * kode unit di baris "Blok | No.", total progres di baris "JUMLAH TOTAL".
 * Menggantikan Matrix sebagai sumber progres bangunan dan LOT di Data Rumah.
 */

/**
 * Isi satu sheet subkon seperti berkas asli.
 *
 * @param  list<array{0: string, 1: int, 2: float}>  $unit  [blok, nomor, total]
 * @param  string  $letakTotal  'sama' = di baris JUMLAH TOTAL, 'bawah' = baris sesudahnya, 'blok' = di kolom Blok
 */
function sheetProgres(Worksheet $sheet, int $barisJudul, int $kolomAwal, array $unit, string $letakTotal = 'bawah'): void
{
    $sheet->setCellValue('B2', 'BOBOT');
    $sheet->setCellValue('B7', 'NO');
    $sheet->setCellValue('C7', 'PEKERJAAN');
    $sheet->setCellValue('B'.($barisJudul + 2), 'I');
    $sheet->setCellValue('C'.($barisJudul + 2), 'PEKERJAAN PERSIAPAN');
    $sheet->setCellValue('B98', 'JUMLAH TOTAL ');

    foreach ($unit as $i => [$blok, $nomor, $total]) {
        $k = $kolomAwal + $i * 2;
        $sheet->setCellValue([$k, $barisJudul], 'Blok');
        $sheet->setCellValue([$k + 1, $barisJudul], 'No.');
        $sheet->setCellValue([$k, $barisJudul + 1], $blok);
        $sheet->setCellValue([$k + 1, $barisJudul + 1], $nomor);

        match ($letakTotal) {
            'sama' => $sheet->setCellValue([$k + 1, 98], $total),
            'blok' => $sheet->setCellValue([$k, 98], $total),
            default => $sheet->setCellValue([$k + 1, 99], $total),
        };
    }
}

/**
 * Sheet REKAP seperti berkas asli: tabel SPK rumah (dengan kolom LOT), lalu tabel SPK
 * infrastruktur tanpa kolom LOT yang tidak boleh ikut terbaca.
 *
 * @param  list<array{0: string, 1: string, 2: string, 3: int, 4: string, 5: string, 6?: ?int, 7?: float, 8?: float}>  $baris  [lot, subcon, nomor, vol, type blok, ket, tanggal seri, rencana, minggu lalu]
 */
function sheetRekap(Worksheet $sheet, int $barisJudul, array $baris): void
{
    foreach (['A' => 'NO', 'B' => 'SUB-CONT', 'C' => 'LOT', 'D' => 'SPK/ADD', 'E' => 'VOL', 'F' => 'SAT', 'G' => 'TYPE BLOK ', 'H' => 'PROGRES ', 'K' => "RENCANA \nPROGRESS", 'M' => 'KET'] as $kolom => $teks) {
        $sheet->setCellValue($kolom.$barisJudul, $teks);
    }
    $sheet->setCellValue('H'.($barisJudul + 1), 'MINGGU LALU');
    $sheet->setCellValue('I'.($barisJudul + 1), 'MINGGU SEKARANG');
    $sheet->setCellValue('O'.($barisJudul + 1), 'TANGGAL SPK');
    $sheet->setCellValue('A'.($barisJudul + 2), 'PEMBANGUNAN RUMAH');

    foreach ($baris as $i => $b) {
        $r = $barisJudul + 3 + $i;
        $sheet->fromArray([$i + 1, $b[1], $b[0], $b[2], $b[3], 'UNIT', $b[4]], null, 'A'.$r);
        $sheet->setCellValue('M'.$r, $b[5]);
        $sheet->setCellValue('O'.$r, $b[6] ?? null);
        $sheet->setCellValue('K'.$r, $b[7] ?? null);
        $sheet->setCellValue('H'.$r, $b[8] ?? null);
    }

    $infra = $barisJudul + 5 + count($baris);
    $sheet->fromArray(['NO', 'SUB-CONT', 'SPK/ADD', null, 'VOL'], null, 'A'.$infra);
    $sheet->fromArray([1, 'Edi p', 'Add 001/LMI-GA/SPK/IV/2026', null, 34494], null, 'A'.($infra + 1));
}

function berkasProgresTiruan(float $progres5A = 87.27): string
{
    $buku = new Spreadsheet;
    $buku->removeSheetByIndex(0);

    // Rangkuman dan jadwal punya kata Blok/No juga, tapi bukan progres per unit.
    // REKAP terbaru tidak lagi memuat lot yang sudah selesai; ARSIP REKAP masih.
    sheetRekap($buku->createSheet()->setTitle('REKAP'), 6, [
        ['5A', 'Denny C H ', '039/LMI-GA/SPK/IX/2026', 2, 'Ac,15 s/d 16 Type Arjuna (30/60)', 'On Progress', 46062, 0.85, 0.8381],
        ['5B', 'Denny C H ', '040A/LMI-GA/SPK/IX/2026', 2, 'Cb.09,10 Type Arjuna (30/60)', 'On Progress'],
        ['4E', 'Atthaya N', '029/LMI-GA/SPK/VII/2026', 2, 'Ad 17, Bb 01 Type Bima (30+/60 & 78)', 'On Progress'],
        ['5D', 'Kastari ', '042/LMI-GA/SPK/IX/2026', 1, 'Ad 01 Type Bima (30+/60 & 78)', 'On Progress'],
        ['6C', 'Zaenal Roif', '051/LMI-GA/SPK/VII/2026', 1, 'Ac 02 s/d 13 Type Arjuna (30/60)', 'On Progress'],
        ['7A', 'Atthaya N', '054/LMI-GA/SPK/VII/2026', 6, 'Bc 02,03,04 Type Arjuna (30/60)', 'On Progress'],
    ]);
    sheetRekap($buku->createSheet()->setTitle('ARSIP REKAP '), 5, [
        ['1', 'Fatimah Azzahra', '002/LMI-GA/SPK/II/2026', 2, 'Aa 01-02 Type Arjuna (30/60)', 'Selesai', 46062],
        ['5A', 'Deny', '039/LMI-GA/SPK/IX/2026', 2, 'Ac 15-16 Type Arjuna (30/60)', 'On Progress'],
    ]);
    sheetProgres($buku->createSheet()->setTitle('TIME SCHEDULE EKO AE'), 8, 8, [['AC', 15, 10]]);

    sheetProgres($buku->createSheet()->setTitle('Fatimah Azzahra 1 AA '), 8, 8, [['Aa', 1, 100], ['Aa', 2, 100]], 'sama');
    sheetProgres($buku->createSheet()->setTitle('Denny Lot 5A Blok(AC)'), 10, 5, [['AC', 15, $progres5A], ['AC', 16, $progres5A]]);
    sheetProgres($buku->createSheet()->setTitle('Denny Lot 5B Blok(Cb)'), 9, 5, [['CB', 9, 79.98], ['CB', 10, 79.77]], 'blok');
    sheetProgres($buku->createSheet()->setTitle('Atthaya N Lot 4 Bima'), 8, 8, [['BB', 1, 89.74], ['AD', 17, 92.97]], 'sama');
    sheetProgres($buku->createSheet()->setTitle('Kastari Lot 5D AD 17 bima '), 8, 8, [['AD', 17, 80.01]], 'sama');
    sheetProgres($buku->createSheet()->setTitle('Zaenal Lot 6C Blok (ZZ)'), 10, 5, [['ZZ', 9, 50]]);
    $buku->createSheet()->setTitle('Catatan')->setCellValue('A1', 'Rapat Senin');

    $path = tempnam(sys_get_temp_dir(), 'progres').'.xlsx';
    (new PenulisXlsx($buku))->save($path);

    return $path;
}

function rumahProgres(string $blok, string $nomor, float $progres = 0, ?int $lot = null): Rumah
{
    $tipe = TipeRumah::first();

    return Rumah::create([
        'proyek_id' => $tipe->proyek_id, 'tipe_rumah_id' => $tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'terjual',
        'progres_fisik' => $progres, 'lot' => $lot,
    ]);
}

function adminTeknik(): User
{
    $user = User::factory()->create();
    $user->assignRole('admin-teknik');

    return $user;
}

beforeEach(function () {
    $this->seed([RolePermissionSeeder::class, ProyekSeeder::class, TipeRumahSeeder::class]);
    $this->proyekId = Proyek::first()->id;
    session([ProyekAktif::SESI => $this->proyekId]);
    $this->berkas = berkasProgresTiruan();
});

afterEach(function () {
    @unlink($this->berkas);
});

it('membaca kode unit dan total progres dari tiap sheet subkon, apa pun letak kolomnya', function () {
    $bacaan = app(ProgresTeknikService::class)->baca($this->berkas);

    $hasil = collect($bacaan['unit'])->map(fn ($u) => "{$u['blok']}-{$u['nomor']}={$u['progres']}|lot{$u['lot']}")->all();

    expect($hasil)->toBe([
        'AA-1=100|lot1', 'AA-2=100|lot1',
        'AC-15=87.27|lot5', 'AC-16=87.27|lot5',
        // Total yang tertulis di kolom Blok tetap terbaca.
        'CB-9=79.98|lot5', 'CB-10=79.77|lot5',
        'BB-1=89.74|lot4', 'AD-17=92.97|lot4',
        'AD-17=80.01|lot5',
        'ZZ-9=50|lot6',
    ])->and($bacaan['sheet_dilewati'])->toBe(['Catatan']);
});

it('mengambil LOT dari nama sheet dan tanggal progres dari nama berkas', function () {
    expect(ProgresTeknikService::lotDariNamaSheet('Denny Lot 5A Blok(AC&CA)Arjun'))->toBe(5)
        ->and(ProgresTeknikService::lotDariNamaSheet('Attahaya Lot7 Blok DA&DB Na (2)'))->toBe(7)
        ->and(ProgresTeknikService::lotDariNamaSheet('Fatimah Azzahra 1 AA '))->toBe(1)
        ->and(ProgresTeknikService::lotDariNamaSheet('Rekap Mingguan'))->toBeNull()
        ->and(ProgresTeknikService::tanggalDariNamaBerkas('UPDATE 9 DESEMBER  2026  PROGRESS DAN TIME SCHEDULE.xlsx'))->toBe('2026-12-09')
        ->and(ProgresTeknikService::tanggalDariNamaBerkas('progres terbaru.xlsx'))->toBeNull();
});

it('membandingkan dengan Data Rumah dan menahan unit yang tertulis ganda dengan angka berbeda', function () {
    rumahProgres('AA', '1', 100, 1);
    rumahProgres('AC', '15', 80, 6);
    rumahProgres('CB', '9', 85, 5);
    rumahProgres('AD', '17', 86, 4);

    $p = app(ProgresTeknikService::class)->pratinjau($this->proyekId, app(ProgresTeknikService::class)->baca($this->berkas));
    $unit = collect($p['unit'])->keyBy('kode');

    expect($unit['AA-01']['ubah_progres'])->toBeFalse()
        ->and($unit['AC-15']['progres_baru'])->toBe(87.27)
        ->and([$unit['AC-15']['lot_lama'], $unit['AC-15']['lot_baru']])->toBe([6, 5])
        ->and($unit['CB-09']['progres_baru'])->toBe(79.98)
        ->and($p['jumlah'])->toMatchArray(['naik' => 1, 'turun' => 1, 'sama' => 1, 'lot' => 1, 'subcon' => 3, 'diperbarui' => 3])
        ->and($p['ganda'][0]['kode'])->toBe('AD-17')
        ->and(collect($p['ganda'][0]['isi'])->pluck('progres')->all())->toBe([92.97, 80.01])
        ->and($unit)->not->toHaveKey('AD-17')
        ->and(collect($p['tak_dikenal'])->pluck('kode')->all())->toContain('ZZ-09', 'AC-16', 'BB-01');
});

it('menyimpan progres berdesimal dan LOT, mencatat riwayatnya, dan tidak menyentuh unit ganda', function () {
    $user = adminTeknik();
    $ac = rumahProgres('AC', '15', 80, 6);
    $cb = rumahProgres('CB', '9', 85, 5);
    $ad = rumahProgres('AD', '17', 86, 4);
    $diLuarBerkas = rumahProgres('BA', '1', 12, 3);

    $svc = app(ProgresTeknikService::class);
    $unggahan = $svc->simpan($this->proyekId, $svc->baca($this->berkas), '2026-12-09', 'UPDATE 9 DESEMBER.xlsx', null, $user->id);

    // 79,98% tetap 79,98 — kalau dibulatkan, unit ini masuk Mikro (80–100%) padahal belum.
    expect($cb->fresh()->progres_fisik)->toBe(79.98)
        ->and($ac->fresh()->progres_fisik)->toBe(87.27)
        ->and($ac->fresh()->lot)->toBe(5)
        ->and($ac->fresh()->progres_updated_by_user_id)->toBe($user->id)
        ->and($ad->fresh()->progres_fisik)->toBe(86.0)
        ->and($diLuarBerkas->fresh()->progres_fisik)->toBe(12.0);

    $log = RumahProgresLog::where('rumah_id', $cb->id)->sole();

    expect([$log->progres_dari, $log->progres_ke])->toBe([85.0, 79.98])
        ->and($log->catatan)->toBe('Unggah progres Teknik per 09/12/2026 · Denny Lot 5B Blok(Cb)')
        ->and($unggahan->jumlah_diperbarui)->toBe(2)
        ->and($unggahan->tanggal_progres->toDateString())->toBe('2026-12-09')
        ->and(collect($unggahan->dilewati['ganda'])->pluck('kode')->all())->toBe(['AD-17']);
});

it('mengunggah lewat halaman: pratinjau dulu, Data Rumah baru berubah setelah disimpan', function () {
    Storage::fake('private');
    $rumah = rumahProgres('AC', '15', 80, 6);

    $halaman = Livewire::actingAs(adminTeknik())
        ->test('pages::teknik.unggah-progres')
        ->set('berkas', UploadedFile::fake()->createWithContent('UPDATE 9 DESEMBER 2026 PROGRESS.xlsx', file_get_contents($this->berkas)))
        ->assertHasNoErrors()
        ->assertSet('tanggal', '2026-12-09')
        ->assertSee('AC-15')
        ->assertSee('AD-17')
        ->assertSee('tidak diperbarui sampai berkasnya dibetulkan');

    expect($rumah->fresh()->progres_fisik)->toBe(80.0);

    $halaman->call('simpan')->assertHasNoErrors()->assertSet('bacaan', []);

    $unggahan = ProgresTeknikUnggahan::sole();

    expect($rumah->fresh()->progres_fisik)->toBe(87.27)
        ->and($unggahan->nama_berkas)->toBe('UPDATE 9 DESEMBER 2026 PROGRESS.xlsx');

    Storage::disk('private')->assertExists($unggahan->path_berkas);
});

it('menolak berkas tanpa tabel progres per unit', function () {
    $buku = new Spreadsheet;
    $buku->getActiveSheet()->setTitle('Catatan')->setCellValue('A1', 'kosong');
    $path = tempnam(sys_get_temp_dir(), 'progres').'.xlsx';
    (new PenulisXlsx($buku))->save($path);

    Livewire::actingAs(adminTeknik())
        ->test('pages::teknik.unggah-progres')
        ->set('berkas', UploadedFile::fake()->createWithContent('catatan.xlsx', file_get_contents($path)))
        ->assertHasErrors('berkas')
        ->assertSet('bacaan', []);

    @unlink($path);
});

it('menolak tanggal progres yang melewati hari ini', function () {
    Livewire::actingAs(adminTeknik())
        ->test('pages::teknik.unggah-progres')
        ->set('berkas', UploadedFile::fake()->createWithContent('progres.xlsx', file_get_contents($this->berkas)))
        ->set('tanggal', now()->addDay()->toDateString())
        ->call('simpan')
        ->assertHasErrors('tanggal');

    expect(ProgresTeknikUnggahan::count())->toBe(0);
});

it('hanya terbuka untuk yang boleh memperbarui progres', function () {
    $direktur = User::factory()->create();
    $direktur->assignRole('direktur');

    $this->actingAs($direktur)->get(route('teknik.unggah-progres'))->assertForbidden();
    $this->actingAs(adminTeknik())->get(route('teknik.unggah-progres'))->assertOk()->assertSee('Unggah Progres');
});

it('mencatat SPK dari REKAP beserta unit dari sheet-nya dan merapikan master subcon', function () {
    $fa = Subcon::create(['nama' => 'FA', 'is_aktif' => true]);
    $atthaya = Subcon::create(['nama' => 'ATTHAYA N', 'is_aktif' => true]);
    foreach ([['AA', '1'], ['AA', '2'], ['AC', '15'], ['AC', '16'], ['CB', '9'], ['CB', '10'], ['BB', '1'], ['AD', '17']] as [$blok, $nomor]) {
        rumahProgres($blok, $nomor);
    }

    $svc = app(ProgresTeknikService::class);
    $bacaan = $svc->baca($this->berkas);
    $p = $svc->pratinjau($this->proyekId, $bacaan);

    expect(collect($p['spk'])->pluck('keadaan', 'lot')->all())->toBe(['5A' => 'baru', '5B' => 'baru', '4E' => 'baru', '5D' => 'baru', '1' => 'baru'])
        // Lot 7A ada di REKAP tapi tidak punya sheet; sheet Zaenal tidak cocok dengan baris mana pun.
        ->and(collect($p['spk_tanpa_sheet'])->pluck('lot')->all())->toBe(['6C', '7A'])
        ->and($p['sheet_tanpa_spk'])->toBe(['Zaenal Lot 6C Blok (ZZ)'])
        ->and(collect($p['subcon'])->map(fn ($s) => ($s['lama'] ?? '+').' → '.$s['nama'])->sort()->values()->all())
        ->toBe(['+ → Denny C H', '+ → Kastari', 'ATTHAYA N → Atthaya N', 'FA → Fatimah Azzahra']);

    $svc->simpan($this->proyekId, $bacaan, '2026-12-09', 'UPDATE 9 DESEMBER.xlsx', null, adminTeknik()->id);

    $lot1 = Spk::where('nomor', '002/LMI-GA/SPK/II/2026')->with('units.rumah', 'subcon')->sole();
    $lot5a = Spk::where('nomor', '039/LMI-GA/SPK/IX/2026')->with('subcon')->sole();
    $lot4e = Spk::where('nomor', '029/LMI-GA/SPK/VII/2026')->withCount('units')->sole();

    expect([$lot1->status, $lot1->sumber, $lot1->judul])->toBe(['selesai', 'excel', 'Lot 1 · Arjuna (30/60)'])
        ->and($lot1->tanggal_spk->toDateString())->toBe('2026-02-09')
        ->and($lot1->subcon_id)->toBe($fa->id)
        ->and($lot1->units->map(fn ($u) => $u->rumah->kode_unit)->sort()->values()->all())->toBe(['AA-01', 'AA-02'])
        // REKAP terbaru mengalahkan ARSIP; tanggal Februari pada SPK bulan IX dibuang.
        ->and($lot5a->subcon->nama)->toBe('Denny C H')
        ->and($lot5a->tanggal_spk)->toBeNull()
        // Unit ganda (AD-17) tidak dimasukkan ke SPK mana pun.
        ->and($lot4e->units_count)->toBe(1)
        ->and($fa->fresh()->nama)->toBe('Fatimah Azzahra')
        ->and($atthaya->fresh()->nama)->toBe('Atthaya N')
        ->and(Subcon::count())->toBe(4)
        ->and(Rumah::where('blok', 'AA')->where('nomor_unit', '1')->sole()->subcon_id)->toBe($fa->id)
        ->and(ProgresTeknikUnggahan::sole()->ringkasan['spk_baru'])->toBe(5);
});

it('unggahan berikutnya hanya menyesuaikan yang berubah dan tidak menimpa SPK buatan ERP', function () {
    foreach ([['AA', '1'], ['AA', '2'], ['CB', '9'], ['CB', '10']] as [$blok, $nomor]) {
        rumahProgres($blok, $nomor);
    }
    $buatanErp = Spk::create(['proyek_id' => $this->proyekId, 'nomor' => '040A/LMI-GA/SPK/IX/2026', 'judul' => 'Dari alur ERP', 'status' => 'terbit']);

    $svc = app(ProgresTeknikService::class);
    $bacaan = $svc->baca($this->berkas);
    $svc->simpan($this->proyekId, $bacaan, '2026-12-09', 'a.xlsx', null, null);

    $ulang = $svc->pratinjau($this->proyekId, $bacaan);

    expect(collect($ulang['spk'])->pluck('keadaan', 'lot')->only(['1', '5B'])->all())->toEqual(['1' => 'sama', '5B' => 'dilewati'])
        ->and($ulang['jumlah']['perubahan'])->toBe(0)
        ->and($buatanErp->fresh()->judul)->toBe('Dari alur ERP')
        ->and($buatanErp->units()->count())->toBe(0);
});

it('menampilkan daftar SPK dan unitnya bagi yang boleh melihat, dengan progres dari Data Rumah', function () {
    rumahProgres('AC', '15');
    rumahProgres('AC', '16');
    $svc = app(ProgresTeknikService::class);
    $svc->simpan($this->proyekId, $svc->baca($this->berkas), '2026-12-09', 'a.xlsx', null, null);
    $spk = Spk::where('nomor', '039/LMI-GA/SPK/IX/2026')->sole();

    $direktur = User::factory()->create();
    $direktur->assignRole('direktur');

    Livewire::actingAs($direktur)->test('pages::teknik.spk')
        ->assertSet('tab', 'berjalan')
        ->assertSee('039/LMI-GA/SPK/IX/2026')
        ->assertSee('87,27%')
        ->assertDontSee('Buat permintaan SPK');

    $this->actingAs($direktur)->get(route('teknik.spk.show', $spk->id))
        ->assertOk()
        ->assertSee('AC-15')
        ->assertSee('Dicatat dari unggahan progres Teknik')
        // Ketentuan bawaan tidak dipajang untuk SPK asal Excel.
        ->assertDontSee('Retensi');
});

it('memperlihatkan daftar SPK dan ringkasan yang akan disimpan sebelum dikonfirmasi', function () {
    rumahProgres('AC', '15', 80, 6);

    Livewire::actingAs(adminTeknik())
        ->test('pages::teknik.unggah-progres')
        ->set('berkas', UploadedFile::fake()->createWithContent('progres.xlsx', file_get_contents($this->berkas)))
        ->assertSee('Yang akan disimpan')
        ->assertSee('Subcon baru di master')
        ->set('tampil', 'spk')
        ->assertSee('039/LMI-GA/SPK/IX/2026')
        ->assertSee('Lot 5A · Arjuna (30/60)');

    expect(Spk::count())->toBe(0);
});

it('menyembunyikan ubah manual di Data Rumah karena sumbernya unggahan mingguan', function () {
    rumahProgres('AC', '15', 80, 6);

    Livewire::actingAs(adminTeknik())
        ->test('pages::teknik.rumah')
        ->assertSee('AC-15')
        ->assertSee('Unggah Progres')
        ->assertDontSeeHtml('openUpdate(')
        ->assertDontSeeHtml('wire:model.live="terpilih"');
});

it('menyimpan rekap per SPK tiap unggahan dan menghitung kenaikan dari minggu sebelumnya', function () {
    rumahProgres('AC', '15', 80, 6);
    rumahProgres('AC', '16', 80, 6);
    $svc = app(ProgresTeknikService::class);

    $pertama = $svc->simpan($this->proyekId, $svc->baca($this->berkas), '2026-12-09', 'a.xlsx', null, null);
    $rekap = ProgresTeknikService::rekapMingguan($pertama);
    $lot5a = collect($rekap['baris'])->firstWhere('lot', '5A');

    // Unggahan pertama: minggu lalu dari kolom REKAP; lot lama yang tinggal di ARSIP tidak ikut.
    expect($lot5a)->toMatchArray(['progres' => 87.27, 'progres_lalu' => 83.81, 'kenaikan' => 3.46, 'rencana' => 85.0, 'deviasi' => 2.27, 'keterangan' => 'On Progress'])
        ->and(collect($rekap['baris'])->pluck('lot'))->not->toContain('1');

    $berkasKedua = berkasProgresTiruan(90);
    $kedua = $svc->simpan($this->proyekId, $svc->baca($berkasKedua), '2026-12-16', 'b.xlsx', null, null);
    @unlink($berkasKedua);

    $lot5a = collect(ProgresTeknikService::rekapMingguan($kedua)['baris'])->firstWhere('lot', '5A');

    expect($lot5a)->toMatchArray(['progres' => 90.0, 'progres_lalu' => 87.27, 'kenaikan' => 2.73]);
});

it('menampilkan rekap mingguan dan mengunduh PDF-nya bagi yang boleh melihat SPK', function () {
    rumahProgres('AC', '15', 80, 6);
    rumahProgres('AC', '16', 80, 6);
    $svc = app(ProgresTeknikService::class);
    $svc->simpan($this->proyekId, $svc->baca($this->berkas), '2026-12-09', 'a.xlsx', null, null);

    $direktur = User::factory()->create();
    $direktur->assignRole('direktur');

    Livewire::actingAs($direktur)->test('pages::teknik.rekap-mingguan')
        ->assertSee('039/LMI-GA/SPK/IX/2026')
        ->assertSee('87,27%')
        ->assertSee('+3,46%')
        ->call('unduhPdf')
        ->assertFileDownloaded('Rekap Progress Mingguan 2026-12-09.pdf');

    $adminKpr = User::factory()->create();
    $adminKpr->assignRole('admin-kpr');
    $this->actingAs($adminKpr)->get(route('teknik.rekap-mingguan'))->assertForbidden();
});

it('menampilkan SPK berjalan di dashboard teknik dan mengingatkan bila lama tidak diunggah', function () {
    rumahProgres('AC', '15', 80, 6);
    rumahProgres('AC', '16', 80, 6);
    $svc = app(ProgresTeknikService::class);
    $unggahan = $svc->simpan($this->proyekId, $svc->baca($this->berkas), now()->subDays(2)->toDateString(), 'a.xlsx', null, null);
    $teknik = adminTeknik();

    Livewire::actingAs($teknik)->test('pages::dashboard.teknik')
        ->assertSee('SPK Berjalan')
        ->assertSee('Lot 5A · Denny C H')
        ->assertDontSee('Saatnya unggah progres minggu ini');

    $unggahan->update(['tanggal_progres' => now()->subDays(10)->toDateString()]);

    Livewire::actingAs($teknik)->test('pages::dashboard.teknik')
        ->assertSee('Saatnya unggah progres minggu ini');
});

it('menyusun progres semua unit per LOT dari SPK di REKAP dan mengunduhnya dalam format Excel Teknik', function () {
    foreach ([['AA', '1'], ['AA', '2'], ['AC', '15'], ['AC', '16'], ['CB', '9'], ['CB', '10'], ['BB', '1'], ['AD', '17']] as [$blok, $nomor]) {
        rumahProgres($blok, $nomor);
    }
    $svc = app(ProgresTeknikService::class);
    $unggahan = $svc->simpan($this->proyekId, $svc->baca($this->berkas), '2026-12-09', 'a.xlsx', null, null);

    $lot = collect(ProgresTeknikService::progresSemuaUnit($unggahan));

    // Lot 1 hanya ada di ARSIP REKAP; SPK 5D tidak punya unit karena AD-17 tertahan sebagai unit ganda.
    expect($lot->pluck('lot')->all())->toBe(['4E', '5A', '5B'])
        ->and($lot->firstWhere('lot', '5A'))->toMatchArray(['nomor' => '039/LMI-GA/SPK/IX/2026', 'subcon' => 'Denny C H', 'rata' => 87.27])
        ->and(collect($lot->firstWhere('lot', '5B')['unit'])->pluck('progres', 'kode')->all())->toEqual(['CB-09' => 79.98, 'CB-10' => 79.77]);

    // Bila diminta, SPK yang sudah selesai (ARSIP REKAP) ikut — sesudah SPK berjalan.
    $denganSelesai = collect(ProgresTeknikService::progresSemuaUnit($unggahan, true));

    expect($denganSelesai->pluck('lot')->all())->toBe(['4E', '5A', '5B', '1'])
        ->and($denganSelesai->firstWhere('lot', '1'))->toMatchArray(['selesai' => true, 'subcon' => 'Fatimah Azzahra'])
        ->and($denganSelesai->firstWhere('lot', '5A')['selesai'])->toBeFalse();

    // Unduhan memuat semua unit, urut LOT seperti berkas Admin Teknik.
    $sheet = (new ProgresSemuaUnitExport(Proyek::find($this->proyekId), $unggahan))->spreadsheet()->getActiveSheet();
    $baris = collect($sheet->rangeToArray('A4:D'.$sheet->getHighestRow(), null, false, false));

    expect($sheet->rangeToArray('A3:D3')[0])->toBe(['NO', 'UNIT', 'PROGRES', 'LOT'])
        ->and($baris->pluck(3)->unique()->values()->all())->toEqual([1, '4E', '5A', '5B'])
        ->and(array_slice($baris->firstWhere(1, 'AC 15'), 1))->toEqual(['AC 15', 0.8727, '5A']);
});

it('menampilkan progres semua unit dengan pencarian kode unit bagi yang boleh melihat SPK', function () {
    foreach ([['AA', '1'], ['AA', '2'], ['AC', '15'], ['AC', '16'], ['CB', '9'], ['CB', '10'], ['BB', '1']] as [$blok, $nomor]) {
        rumahProgres($blok, $nomor);
    }
    $svc = app(ProgresTeknikService::class);
    $svc->simpan($this->proyekId, $svc->baca($this->berkas), '2026-12-09', 'a.xlsx', null, null);

    Livewire::actingAs(adminTeknik())->test('pages::teknik.progres-unit')
        ->assertSee('LOT 5A · Denny C H')
        // SPK yang sudah selesai ikut tampil di bagian tersendiri, di bawah yang berjalan.
        ->assertSeeInOrder(['LOT 5A · Denny C H', 'SPK selesai', 'LOT 1 · Fatimah Azzahra'])
        ->assertSee('Rata-rata SPK berjalan')
        ->assertSee('AC-15')
        ->assertSee('87,27%')
        ->set('cari', 'cb 9')
        ->assertSee('CB-09')
        ->assertDontSee('AC-15')
        ->set('cari', '')
        ->set('belumSelesai', true)
        ->assertSee('AC-16')
        ->call('unduhExcel')
        ->assertFileDownloaded('PROGRES SEMUA UNIT 2026-12-09.xlsx');

    // Sama dengan Rekap Mingguan: cukup izin lihat SPK (Direktur di prod tidak memegang izin Data Rumah).
    $hanyaSpk = User::factory()->create();
    $hanyaSpk->givePermissionTo('teknik.spk.lihat');
    $this->actingAs($hanyaSpk)->get(route('teknik.progres-unit'))->assertOk();

    $adminKpr = User::factory()->create();
    $adminKpr->assignRole('admin-kpr');
    $this->actingAs($adminKpr)->get(route('teknik.progres-unit'))->assertForbidden();
});

it('membandingkan unggahan ulang di minggu yang sama dengan minggu sebelumnya', function () {
    rumahProgres('AC', '15', 80, 6);
    rumahProgres('AC', '16', 80, 6);
    $svc = app(ProgresTeknikService::class);
    $svc->simpan($this->proyekId, $svc->baca($this->berkas), '2026-12-09', 'a.xlsx', null, null);

    // Berkas minggu berikutnya sempat salah diunggah, lalu diunggah ulang yang benar.
    $salah = berkasProgresTiruan(95);
    $svc->simpan($this->proyekId, $svc->baca($salah), '2026-12-16', 'salah.xlsx', null, null);
    @unlink($salah);
    $benar = berkasProgresTiruan(90);
    $ulang = $svc->simpan($this->proyekId, $svc->baca($benar), '2026-12-16', 'benar.xlsx', null, null);
    @unlink($benar);

    $lot5a = collect(ProgresTeknikService::rekapMingguan($ulang)['baris'])->firstWhere('lot', '5A');

    expect($lot5a)->toMatchArray(['progres' => 90.0, 'progres_lalu' => 87.27, 'kenaikan' => 2.73]);

    Livewire::actingAs(adminTeknik())->test('pages::teknik.rekap-mingguan')
        ->assertViewHas('pilihan', fn ($p) => $p->count() === 2 && $p->first()->id === $ulang->id);
});
