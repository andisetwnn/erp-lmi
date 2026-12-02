<?php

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
 * Data Legal sebagai satu tabel untuk semua unit (26 Nov 2026, kolomnya mengikuti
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
        // Ketujuh kartu ringkasan selalu tampil supaya ukurannya tetap sama, walau isinya nol.
        ->assertSee('Sudah balik nama')
        ->assertSee('Luas beda')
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
        ->assertSee('Data legal FA-09');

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

it('menganggap luas cocok bila bidang pertama atau jumlah dua bidang pas dengan tipe', function () {
    $luasTipe = (float) $this->tipe->luas_tanah;
    $a = unitDs('FO', '1');
    $b = unitDs('FO', '2');
    $c = unitDs('FO', '3');
    // Tanah unit terbagi dua bidang: dijumlahkan.
    Sertifikat::create(['rumah_id' => $a->id, 'nib' => 'A1', 'luas_sertifikat' => $luasTipe - 10, 'nib_2' => 'A2', 'luas_sertifikat_2' => 10]);
    Sertifikat::create(['rumah_id' => $b->id, 'nib' => 'B1', 'luas_sertifikat' => $luasTipe + 28]);
    // Sertifikat baru hasil gabungan; bidang kedua berisi bidang lamanya, tidak dijumlahkan.
    Sertifikat::create(['rumah_id' => $c->id, 'nib' => 'C1', 'luas_sertifikat' => $luasTipe, 'nib_2' => 'C2+C3', 'luas_sertifikat_2' => $luasTipe]);

    // Kolom luas memakai master tipe rumah; luas sertifikat hanya muncul kalau beda.
    halamanDs()->call('pakaiTahap', 'luas_beda')
        ->assertSee('FO-02')
        ->assertSee('sert. '.rtrim(rtrim(number_format($luasTipe + 28, 2, ',', ''), '0'), ','))
        ->assertDontSee('FO-01')
        ->assertDontSee('FO-03');
});
