<?php

use App\Exports\DataLegalExport;
use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Sertifikat;
use App\Models\Master\Spr;
use App\Models\Master\TipeRumah;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/**
 * Data Sertifikat sebagai satu tabel untuk semua unit (26 Nov 2026, kolomnya mengikuti
 * Excel tim legal 2 Des 2026): tanpa pengajuan dan tanpa penyerahan ke bank, isi
 * langsung di sel, Enter pindah ke unit berikutnya, dan PBG se-blok.
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->sales = Sales::create([
        'kode' => 'SLS-DS', 'nama' => 'Sales Sertifikat', 'is_aktif' => true,
        'dbos_username' => 'sales-ds', 'dbos_password' => 'rahasia123',
    ]);

    $this->legal = User::factory()->create();
    $this->legal->assignRole('admin-legal');
    $this->actingAs($this->legal);
});

function unitDs(string $blok, string $nomor): Rumah
{
    return Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'available',
    ]);
}

function konsumenDs(Rumah $rumah, string $nama, string $status = 'akad', ?string $tglAkad = null): Spr
{
    $prospect = ProspectCustomer::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'nama_lengkap' => $nama, 'hp' => '628100003333', 'sumber' => 'Walk-in', 'status' => 'finish',
    ]);
    $booking = Booking::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    return Spr::create([
        'booking_id' => $booking->id, 'sales_id' => test()->sales->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/11/'.$rumah->id,
        'tanggal_spr' => now(), 'jenis_pembayaran' => 'kpr', 'status' => $status,
        'harga_jual' => 198_000_000, 'total_harga' => 198_000_000, 'um_net' => 15_000_000,
        'tgl_akad' => $tglAkad,
    ]);
}

function halamanDs()
{
    return Livewire::withQueryParams(['proyek' => test()->proyek->id])->test('pages::perizinan.data-sertifikat');
}

it('menampilkan semua unit proyek tanpa perlu diajukan dulu', function () {
    unitDs('FA', '1');
    unitDs('FA', '2');

    halamanDs()
        ->assertSee('FA-01')
        ->assertSee('FA-02')
        // Kartu ringkasan selalu tampil supaya ukurannya tetap sama, walau isinya nol.
        ->assertSee('Sudah balik nama')
        // Alur tiga langkah lama tidak lagi ditautkan, dan penyerahan ke bank belum dipakai.
        ->assertDontSee('Kelola Sertifikat')
        ->assertDontSee('Input Pengajuan Sertifikat')
        ->assertDontSee('Diserahkan ke bank')
        ->assertDontSee('Ke Bank');
});

it('membuka jendela isian lebih dulu saat baris diklik, tanpa mengubah data', function () {
    $a = unitDs('FA', '9');

    halamanDs()
        ->call('bukaDetail', $a->id)
        ->assertSet('detailRumahId', $a->id)
        ->assertSee('Data sertifikat FA-09');

    expect(Sertifikat::where('rumah_id', $a->id)->exists())->toBeFalse();
});

it('mengisi NIB sertifikat lewat jendela isian', function () {
    $a = unitDs('FB', '1');

    halamanDs()
        ->call('bukaDetail', $a->id)
        ->set('isian.nib', '10.10.000172345.0')
        ->call('simpanDetail')
        ->assertHasNoErrors()
        ->assertSet('detailRumahId', null);

    // Sertifikat elektronik cukup dikenali dari NIB-nya.
    expect(Sertifikat::where('rumah_id', $a->id)->value('nib'))->toBe('10.10.000172345.0')
        ->and(Activity::where('event', 'sertifikat.terbit')->count())->toBe(1);
});

it('menahan NIB yang sudah tercatat di unit lain sampai dikonfirmasi', function () {
    $a = unitDs('FC', '1');
    $b = unitDs('FC', '2');
    Sertifikat::create(['rumah_id' => $a->id, 'nib' => '00777']);

    $halaman = halamanDs()
        ->call('bukaDetail', $b->id)
        ->set('isian.nib', '00777')
        ->call('simpanDetail');

    expect($halaman->get('peringatan'))->toHaveCount(1)
        ->and(Sertifikat::where('rumah_id', $b->id)->exists())->toBeFalse();

    $halaman->call('simpanDetail', true);

    expect(Sertifikat::where('rumah_id', $b->id)->value('nib'))->toBe('00777');
});

it('mengisi nomor PBG untuk unit lain di blok yang sama yang masih kosong', function () {
    $a = unitDs('FD', '1');
    $b = unitDs('FD', '2');
    $c = unitDs('FD', '3');
    $lain = unitDs('FE', '1');
    Sertifikat::create(['rumah_id' => $c->id, 'pbg_nomor' => 'PBG LAMA']);

    halamanDs()
        ->call('bukaDetail', $a->id)
        ->set('isian.pbg_nomor', 'SK-PBG-320111-11032026-001')
        ->set('isian.pbg_tanggal', '2026-03-11')
        ->set('pbgSeBlok', true)
        ->call('simpanDetail')
        ->assertHasNoErrors();

    $pbg = fn (Rumah $r) => Sertifikat::where('rumah_id', $r->id)->value('pbg_nomor');

    expect($pbg($a))->toBe('SK-PBG-320111-11032026-001')
        ->and(Sertifikat::where('rumah_id', $b->id)->first()->pbg_tanggal->toDateString())->toBe('2026-03-11')
        ->and($pbg($b))->toBe('SK-PBG-320111-11032026-001')
        ->and($pbg($c))->toBe('PBG LAMA')
        ->and($pbg($lain))->toBeNull();
});

it('menerima luas dengan koma desimal', function () {
    $a = unitDs('FH', '1');

    halamanDs()
        ->call('bukaDetail', $a->id)
        ->set('isian.luas_sertifikat', '60,5')
        ->call('simpanDetail')
        ->assertHasNoErrors();

    expect((float) Sertifikat::where('rumah_id', $a->id)->value('luas_sertifikat'))->toBe(60.5);
});

it('menghitung dan menyaring unit sudah akad yang belum punya sertifikat', function () {
    $a = unitDs('FF', '1');
    $b = unitDs('FF', '2');
    unitDs('FF', '3');
    konsumenDs($a, 'KONSUMEN FF1');
    konsumenDs($b, 'KONSUMEN FF2');
    Sertifikat::create(['rumah_id' => $b->id, 'nib' => '222']);

    $halaman = halamanDs();

    expect($halaman->viewData('ringkasan')['akad_belum_sertifikat'])->toBe(1);

    $halaman->call('pakaiTahap', 'akad_belum_sertifikat')
        ->assertSee('KONSUMEN FF1')
        ->assertDontSee('KONSUMEN FF2')
        ->assertDontSee('FF-03');
});

it('mengurutkan nomor unit secara angka', function () {
    foreach (['10', '2', '9'] as $nomor) {
        unitDs('FG', $nomor);
    }

    $urutan = halamanDs()->viewData('units')->getCollection()
        ->filter(fn (Rumah $r) => $r->blok === 'FG')->map(fn (Rumah $r) => $r->kode_unit)->values()->all();

    expect($urutan)->toBe(['FG-02', 'FG-09', 'FG-10']);
});

it('menyimpan berkas sertifikat dari jendela lengkap', function () {
    Storage::fake('private');
    $a = unitDs('FJ', '1');

    halamanDs()
        ->call('bukaDetail', $a->id)
        ->set('isian.nib', '333')
        ->set('berkas', UploadedFile::fake()->create('Sertifikat FJ-01.pdf', 200, 'application/pdf'))
        ->call('simpanDetail')
        ->assertHasNoErrors();

    $s = Sertifikat::where('rumah_id', $a->id)->first();

    expect($s->file_original_name)->toBe('Sertifikat FJ-01.pdf');
    Storage::disk('private')->assertExists($s->file_path);
});

it('membolehkan direktur melihat tapi tidak mengisi', function () {
    $a = unitDs('FK', '1');
    $direktur = User::factory()->create();
    $direktur->assignRole('direktur');
    $this->actingAs($direktur);

    $this->get(route('perizinan.sertifikat.index', ['proyek' => $this->proyek->id]))->assertOk()->assertSee('FK-01');

    halamanDs()->call('bukaDetail', $a->id)->set('isian.nib', '123')->call('simpanDetail')->assertForbidden();
});

it('menghitung unit yang tertahan di antara akad, AJB, dan balik nama', function () {
    $a = unitDs('FL', '1');
    $b = unitDs('FL', '2');
    $c = unitDs('FL', '3');
    foreach ([$a, $b, $c] as $i => $r) {
        konsumenDs($r, "KONSUMEN FL{$i}", 'akad', '2026-06-10');
    }
    // a: akad saja · b: sudah AJB · c: sudah balik nama
    Sertifikat::create(['rumah_id' => $b->id, 'nib' => 'B1', 'ajb_nomor' => '589/2026', 'ajb_tanggal' => '2026-09-14']);
    Sertifikat::create(['rumah_id' => $c->id, 'nib' => 'C1', 'ajb_nomor' => '590/2026', 'ajb_tanggal' => '2026-09-14', 'balik_nama_tanggal' => '2026-10-07']);

    $ringkasan = halamanDs()->viewData('ringkasan');

    expect($ringkasan['akad_belum_ajb'])->toBe(1)
        ->and($ringkasan['ajb_belum_balik_nama'])->toBe(1)
        ->and($ringkasan['balik_nama'])->toBe(1);

    halamanDs()->call('pakaiTahap', 'akad_belum_ajb')
        ->assertSee('KONSUMEN FL0')
        ->assertDontSee('KONSUMEN FL1');
});

it('menampilkan tanggal akad dan bank dari SPR', function () {
    $a = unitDs('FM', '1');
    konsumenDs($a, 'KONSUMEN FM', 'akad', '2026-06-11');

    halamanDs()->assertSee('11/06/26');
});

it('mengingatkan AJB yang lebih awal dari akad', function () {
    $a = unitDs('FN', '1');
    konsumenDs($a, 'KONSUMEN FN', 'akad', '2026-06-11');

    $halaman = halamanDs()
        ->call('bukaDetail', $a->id)
        ->set('isian.ajb_tanggal', '2026-05-01')
        ->call('simpanDetail');

    expect($halaman->get('peringatan'))->toHaveCount(1)
        ->and($halaman->get('peringatan')[0])->toContain('lebih awal dari akad')
        ->and(Sertifikat::where('rumah_id', $a->id)->exists())->toBeFalse();
});

it('menampilkan luas tanah dari master walau luas di sertifikat berbeda', function () {
    $luasTipe = rtrim(rtrim(number_format((float) $this->tipe->luas_tanah, 2, ',', ''), '0'), ',');
    $a = unitDs('FO', '1');
    Sertifikat::create(['rumah_id' => $a->id, 'nib' => 'A1', 'luas_sertifikat' => 987]);

    // Keputusan 2 Des 2026: luas ikut master, tanpa kartu "Luas beda".
    halamanDs()
        ->assertSee($luasTipe)
        ->assertDontSee('987')
        ->assertDontSee('Luas beda');
});

it('mengunduh Excel dengan susunan seperti berkas tim legal', function () {
    $a = unitDs('FP', '1');
    unitDs('FP', '2');
    $spr = konsumenDs($a, 'Budi Legal', 'akad', '2026-06-11');
    $spr->pemberkasan()->create(['bank_kode' => 'BSN']);
    Sertifikat::create([
        'rumah_id' => $a->id, 'pbg_nomor' => 'SK-PBG-001', 'pbg_tanggal' => '2026-03-11',
        'nib' => '10.10.000158520.0', 'luas_sertifikat' => 60, 'nib_2' => '10.10.000144432.0+10.10.000144454.0', 'luas_sertifikat_2' => '28+32',
        'nop_pbb' => '32.03.220.001.011-0635',
        'ppjb_nomor' => '33', 'ppat' => 'R ARS', 'ajb_nomor' => '589/2026', 'ajb_tanggal' => '2026-09-14',
        'balik_nama_tanggal' => '2026-10-07', 'balik_nama_kode' => 'ED2/JB',
    ]);

    halamanDs()->call('unduhExcel')->assertFileDownloaded();

    $sheet = (new DataLegalExport($this->proyek))->spreadsheet()->getActiveSheet();
    $baris = collect(range(5, $sheet->getHighestRow()))->first(fn ($r) => $sheet->getCell('C'.$r)->getValue() === 'FP01');
    $sel = fn (string $kolom) => $sheet->getCell($kolom.$baris)->getValue();

    expect($sheet->getCell('B1')->getValue())->toStartWith('DATA PERUMAHAN')
        ->and($sheet->getCell('E2')->getValue())->toBe('SHGB I')
        ->and($sheet->getMergeCells())->toHaveKey('S2:T2')
        ->and($sel('B'))->toBe('BUDI LEGAL')
        ->and($sel('E'))->toBe('10.10.000158520.0')
        ->and($sel('H'))->toBe('28+32')
        ->and($sel('I'))->toBe('SK-PBG-001')
        ->and($sel('J'))->toBe('11-03-2026')
        ->and($sel('L'))->toBe('11-06-2026')
        ->and($sel('M'))->not->toBeNull()
        ->and($sel('N'))->toBe('33')
        ->and($sel('O'))->toBe('11-06-2026')
        ->and($sel('P'))->toBe('589/2026')
        ->and($sel('Q'))->toBe('14-09-2026')
        ->and($sel('S'))->toBe('10.10.000158520.0')
        ->and($sel('T'))->toBe('ED2/JB/07-10-2026');

    // Unit tanpa akad: nama dan kolom akad dibiarkan kosong, seperti berkas aslinya.
    $baris = collect(range(5, $sheet->getHighestRow()))->first(fn ($r) => $sheet->getCell('C'.$r)->getValue() === 'FP02');
    expect($sheet->getCell('B'.$baris)->getValue())->toBeNull()
        ->and($sheet->getCell('L'.$baris)->getValue())->toBeNull();
});
