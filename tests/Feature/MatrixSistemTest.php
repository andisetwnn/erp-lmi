<?php

use App\Exports\MatrixSistemExport;
use App\Models\Master\BiayaTambahanRealisasi;
use App\Models\Master\Booking;
use App\Models\Master\PromoPenjualan;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\SprPemberkasan;
use App\Models\Master\SprRealisasiPembayaran;
use App\Models\Master\TipeRumah;
use App\Models\Matrix\MatrixUnit;
use App\Models\User;
use App\Services\MatrixSistemService;
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Matrix dari Sistem (2 Des 2026): laporan Monitoring Akad yang disusun dari data
 * ERP — SPR, realisasi UM, pemberkasan, data sertifikat — bukan berkas Excel.
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->sales = Sales::create(['kode' => 'SLS-MX', 'nama' => 'Sales Matrix', 'is_aktif' => true,
        'dbos_username' => 'sales-mx', 'dbos_password' => 'rahasia123']);

    $this->direktur = User::factory()->create();
    $this->direktur->assignRole('direktur');
    $this->actingAs($this->direktur);
    session([ProyekAktif::SESI => $this->proyek->id]);
});

function unitMx(string $blok, string $nomor, array $isi = []): Rumah
{
    return Rumah::create($isi + [
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'terjual',
    ]);
}

function sprMx(Rumah $rumah, string $nama, array $isi = []): Spr
{
    $prospect = ProspectCustomer::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'nama_lengkap' => $nama, 'hp' => '628100007777', 'sumber' => 'Walk-in', 'status' => 'finish',
    ]);
    $booking = Booking::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    return Spr::create($isi + [
        'booking_id' => $booking->id, 'sales_id' => test()->sales->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/12/'.$rumah->id,
        'tanggal_spr' => '2026-09-01', 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
        'harga_jual' => 198_000_000, 'total_harga' => 198_000_000, 'nilai_kpr' => 179_000_000, 'um_net' => 10_000_000,
    ]);
}

/** @return array<string, MatrixUnit> */
function barisMx(): array
{
    return app(MatrixSistemService::class)->unit(test()->proyek->id)->keyBy('kode_unit')->all();
}

it('tetap menghitung unit akad walau ada SPR batal yang tercatat belakangan', function () {
    // Kasus DB-05 (21 Des 2026): SPR batal hasil impor data lama bertanggal Mei, tapi
    // nomor urutnya lebih besar dari SPR akad — unitnya sempat hilang dari tab Akad.
    $unit = unitMx('MX', '9', ['lot' => 4, 'progres_fisik' => 100]);
    $akad = sprMx($unit, 'KONSUMEN AKAD', ['status' => 'akad', 'tgl_akad' => '2026-09-24']);
    sprMx($unit, 'KONSUMEN BATAL MEI', ['status' => 'cancelled', 'tanggal_spr' => '2026-05-08', 'nomor_spr' => 'SPR/2026/05/LAMA']);

    expect($unit->fresh()->sprAktif?->id)->toBe($akad->id)
        ->and(Rumah::with('sprAktif')->whereKey($unit->id)->first()->sprAktif?->id)->toBe($akad->id)
        ->and(barisMx()['MX-09']->kategori)->toBe('akad');
});

it('menyusun tahap dan sheet tiap unit dari data sistem', function () {
    sprMx(unitMx('MX', '1', ['lot' => 2, 'progres_fisik' => 80]), 'KONSUMEN AKAD', ['status' => 'akad', 'tgl_akad' => '2026-11-01']);
    $sp3k = sprMx(unitMx('MX', '2', ['lot' => 2, 'progres_fisik' => 100]), 'KONSUMEN SP3K');
    SprPemberkasan::create(['spr_id' => $sp3k->id, 'bank_kode' => 'BSN', 'bm_tanggal' => '2026-09-10',
        'wcr_tanggal' => '2026-09-20', 'sp3k_tanggal' => '2026-10-01', 'catatan' => 'ANALIS NOBU']);
    sprMx(unitMx('MX', '3'), 'KONSUMEN TANPA LOT');
    sprMx(unitMx('MX', '4', ['lot' => 3, 'progres_fisik' => 60]), 'KONSUMEN TUNAI', ['jenis_pembayaran' => 'cash', 'nilai_kpr' => 0]);
    unitMx('MX', '5', ['status' => 'available', 'lot' => 1, 'progres_fisik' => 30]);
    unitMx('MX', '6', ['status' => 'draft']);

    $b = barisMx();

    expect([$b['MX-01']->kategori, $b['MX-01']->seksi])->toBe(['akad', 'SUDAH AKAD'])
        ->and([$b['MX-02']->kategori, $b['MX-02']->seksi])->toBe(['mikro', 'TERBIT SP3K'])
        ->and($b['MX-02']->bank_ko)->toBe('BSN')
        ->and($b['MX-02']->keterangan)->toBe('ANALIS NOBU')
        ->and([$b['MX-03']->kategori, $b['MX-03']->seksi])->toBe(['non_lot', 'BERKAS BELUM LENGKAP'])
        ->and([$b['MX-04']->kategori, $b['MX-04']->seksi])->toBe(['makro_a', 'CASH'])
        ->and([$b['MX-05']->kategori, $b['MX-05']->seksi])->toBe(['makro_b', 'STOK'])
        // Unit yang belum dirilis tidak ikut laporan.
        ->and($b)->not->toHaveKey('MX-06');
});

it('menghitung UM masuk, persen, dan sisa dari realisasi pembayaran', function () {
    $spr = sprMx(unitMx('MY', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN UM');
    SprRealisasiPembayaran::create(['spr_id' => $spr->id, 'jenis' => 'bf', 'tanggal_bayar' => '2026-09-01', 'jumlah' => 1_000_000, 'nomor_kwitansi' => 'MY1']);
    SprRealisasiPembayaran::create(['spr_id' => $spr->id, 'jenis' => 'um', 'tanggal_bayar' => '2026-10-05', 'jumlah' => 4_000_000, 'nomor_kwitansi' => 'MY2']);

    $u = barisMx()['MY-01'];

    expect((float) $u->total_um)->toBe(10_000_000.0)
        ->and((float) $u->akumulasi_um)->toBe(5_000_000.0)
        ->and((float) $u->persen_um)->toBe(0.5)
        ->and((float) $u->sisa_um)->toBe(5_000_000.0)
        ->and($u->tgl_bayar_terakhir->toDateString())->toBe('2026-10-05');
});

it('menampilkan tab Mikro dengan rentang 80–100% dan tab Akad', function () {
    sprMx(unitMx('MZ', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN MIKRO');
    sprMx(unitMx('MZ', '2', ['lot' => 1, 'progres_fisik' => 40]), 'KONSUMEN MAKRO');
    sprMx(unitMx('MZ', '3', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN SUDAH AKAD', ['status' => 'akad']);

    $this->get(route('matrix.sistem'))->assertOk()->assertSee('Laporan Matrix');

    Livewire::test('pages::matrix.sistem')
        ->assertSee('KONSUMEN MIKRO')
        ->assertDontSee('KONSUMEN MAKRO')
        ->assertDontSee('KONSUMEN SUDAH AKAD')
        ->call('pilihTab', 'akad')
        ->assertSee('KONSUMEN SUDAH AKAD')
        ->assertDontSee('KONSUMEN MIKRO');
});

it('mencari unit di semua tab, termasuk penulisan blok-nomor yang berbeda', function () {
    sprMx(unitMx('MZ', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN MIKRO');
    sprMx(unitMx('MZ', '3', ['lot' => 1, 'progres_fisik' => 63]), 'KONSUMEN SUDAH AKAD', ['status' => 'akad']);
    sprMx(unitMx('MZ', '30', ['lot' => 1, 'progres_fisik' => 40]), 'KONSUMEN MAKRO');

    // Dari tab Mikro, unit yang sudah akad tetap ketemu tanpa pindah tab.
    foreach (['MZ-03', 'mz3', 'MZ 3'] as $kata) {
        Livewire::test('pages::matrix.sistem')
            ->set('search', $kata)
            ->assertSee('KONSUMEN SUDAH AKAD')
            ->assertDontSee('KONSUMEN MIKRO')
            ->assertDontSee('KONSUMEN MAKRO');
    }

    Livewire::test('pages::matrix.sistem')
        ->set('search', 'makro')
        ->assertSee('KONSUMEN MAKRO')
        ->set('search', '')
        ->assertDontSee('KONSUMEN MAKRO');
});

it('memilih sales tetap ikut tab dan rentang progres, kotak cari hanya nama konsumen dan unit', function () {
    $lain = Sales::create(['kode' => 'SLS-MV', 'nama' => 'Sales Lain', 'is_aktif' => true,
        'dbos_username' => 'sales-mv', 'dbos_password' => 'rahasia123']);
    sprMx(unitMx('MV', '1', ['lot' => 1, 'progres_fisik' => 100]), 'ROSA MIKRO');
    sprMx(unitMx('MV', '2', ['lot' => 1, 'progres_fisik' => 40]), 'TONO MAKRO');
    sprMx(unitMx('MV', '3', ['lot' => 1, 'progres_fisik' => 100]), 'WATI MIKRO', ['sales_id' => $lain->id]);

    // Tab Mikro 80–100%: unit 40% milik sales yang sama tidak ikut muncul.
    Livewire::test('pages::matrix.sistem')
        ->assertViewHas('daftarSales', ['Sales Lain', 'Sales Matrix'])
        ->set('sales', 'Sales Matrix')
        ->assertSee('ROSA MIKRO')
        ->assertDontSee('TONO MAKRO')
        ->assertDontSee('WATI MIKRO');

    // Nama sales di kotak cari tidak lagi membuka semua unitnya lintas tab.
    Livewire::test('pages::matrix.sistem')
        ->set('search', 'Sales Lain')
        ->assertDontSee('WATI MIKRO')
        ->set('search', 'wati')
        ->assertSee('WATI MIKRO');
});

it('menyaring per tahap dan mengurutkan lewat judul kolom', function () {
    $a = sprMx(unitMx('MW', '1', ['lot' => 1, 'progres_fisik' => 100]), 'BUDI WAWANCARA');
    SprPemberkasan::create(['spr_id' => $a->id, 'bm_tanggal' => '2026-09-10', 'wcr_tanggal' => '2026-09-20']);
    sprMx(unitMx('MW', '2', ['lot' => 1, 'progres_fisik' => 100]), 'ANI BERKAS');

    $halaman = Livewire::test('pages::matrix.sistem')
        ->call('pakaiSeksi', 'PROSES BANK')
        ->assertSee('BUDI WAWANCARA')
        ->assertDontSee('ANI BERKAS')
        ->call('pakaiSeksi', 'PROSES BANK')
        ->call('sort', 'nama');

    expect($halaman->viewData('unit')->pluck('nama')->values()->all())->toBe(['ANI BERKAS', 'BUDI WAWANCARA']);
});

it('tertutup untuk peran tanpa izin laporan Matrix', function () {
    $legal = User::factory()->create();
    $legal->assignRole('admin-legal');

    $this->actingAs($legal)->get(route('matrix.sistem'))->assertForbidden();
});

it('memecah status pemberkasan seperti kartu laporan', function () {
    $bl = sprMx(unitMx('MV', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN BL');
    SprPemberkasan::create(['spr_id' => $bl->id, 'bm_tanggal' => '2026-09-10']);

    expect(barisMx()['MV-01']->seksi)->toBe('BL BELUM WAWANCARA');
});

it('mengunduh Excel dengan sheet yang sama dengan tab laporan', function () {
    $sp3k = sprMx(unitMx('MU', '1', ['lot' => 2, 'progres_fisik' => 100]), 'KONSUMEN SP3K');
    SprPemberkasan::create(['spr_id' => $sp3k->id, 'bm_tanggal' => '2026-09-10', 'wcr_tanggal' => '2026-09-20', 'sp3k_tanggal' => '2026-10-01']);
    SprRealisasiPembayaran::create(['spr_id' => $sp3k->id, 'jenis' => 'um', 'tanggal_bayar' => '2026-10-05', 'jumlah' => 4_000_000, 'nomor_kwitansi' => 'MU1']);
    // 79,3% dulu tidak masuk tab Mikro (80–100) maupun Makro (0–70).
    sprMx(unitMx('MU', '4', ['lot' => 2, 'progres_fisik' => 79.3]), 'KONSUMEN 79');
    sprMx(unitMx('MU', '5', ['lot' => 2, 'progres_fisik' => 30]), 'KONSUMEN 30');
    sprMx(unitMx('MU', '2'), 'KONSUMEN NON LOT');
    sprMx(unitMx('MU', '3', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN AKAD', ['status' => 'akad']);

    Livewire::test('pages::matrix.sistem')->call('unduhExcel')->assertFileDownloaded();

    $buku = (new MatrixSistemExport($this->proyek))->spreadsheet();
    expect($buku->getSheetNames())->toBe(['MIKRO', 'MAKRO', 'NON LOT', 'SUDAH AKAD']);

    $nama = fn (string $sheet) => collect($buku->getSheetByName($sheet)->rangeToArray('B1:B60', null, false, false))->flatten()->filter()->values()->all();
    expect($nama('MIKRO'))->toContain('KONSUMEN SP3K')->not->toContain('KONSUMEN 79')
        ->and($nama('MAKRO'))->toContain('KONSUMEN 79', 'KONSUMEN 30')->not->toContain('KONSUMEN SP3K')
        ->and($nama('NON LOT'))->toContain('KONSUMEN NON LOT')
        ->and($nama('SUDAH AKAD'))->toContain('KONSUMEN AKAD');

    // Tanggal tetap tanggal Excel dan uang tetap angka, seperti berkas Matrix.
    $mikro = $buku->getSheetByName('MIKRO');
    $r = collect($mikro->rangeToArray('B1:B60', null, false, true, true))->search(fn ($b) => $b['B'] === 'KONSUMEN SP3K');
    expect($mikro->getCell('X'.$r)->getFormattedValue())->toBe('01/10/2026')
        ->and((float) $mikro->getCell('S'.$r)->getValue())->toBe(4_000_000.0)
        ->and($mikro->getCell('B'.($r - 3))->getValue())->toBe('TERBIT SP3K');
});

it('memasukkan unit di bawah 80% ke tab Makro, tidak ada yang tercecer di antara dua tab', function () {
    sprMx(unitMx('MW', '1', ['lot' => 2, 'progres_fisik' => 79.3]), 'KONSUMEN 79');
    sprMx(unitMx('MW', '2', ['lot' => 2, 'progres_fisik' => 80]), 'KONSUMEN 80');

    Livewire::test('pages::matrix.sistem')
        ->call('pilihTab', 'makro')
        ->assertSet('progMax', '79.99')
        ->assertSee('Rekap unit progres di bawah 80%')
        ->assertSee('KONSUMEN 79')
        ->assertDontSee('KONSUMEN 80')
        ->call('pilihTab', 'mikro')
        ->assertSee('KONSUMEN 80')
        ->assertDontSee('KONSUMEN 79');
});

it('menampilkan data yang sama sebagai lembar Excel, persis susunan berkas unduhan', function () {
    $spr = sprMx(unitMx('ME', '1', ['lot' => 2, 'progres_fisik' => 100]), 'KONSUMEN LEMBAR');
    SprPemberkasan::create(['spr_id' => $spr->id, 'bm_tanggal' => '2026-09-10', 'wcr_tanggal' => '2026-09-20', 'sp3k_tanggal' => '2026-10-01']);
    sprMx(unitMx('ME', '2', ['lot' => 2, 'progres_fisik' => 100]), 'KONSUMEN LAIN', ['sales_id' => Sales::create([
        'kode' => 'SLS-ME', 'nama' => 'Sales Lain', 'is_aktif' => true, 'dbos_username' => 'sales-me', 'dbos_password' => 'rahasia123',
    ])->id]);

    $halaman = Livewire::test('pages::matrix.sistem')
        ->call('pilihTampilan', 'excel')
        ->assertSet('tampilan', 'excel')
        ->assertSeeHtml('class="mx-buku"')
        ->assertSeeInOrder(['DAFTAR MIKRO', 'TERBIT SP3K', 'TOTAL HARGA JUAL', 'KONSUMEN LEMBAR'])
        ->assertSeeInOrder(['MIKRO', 'MAKRO', 'NON LOT', 'SUDAH AKAD']);
    expect($halaman->html())->toContain('>01/10/2026<');

    // Saringan tetap berlaku di Tampilan Excel.
    $halaman->set('sales', 'Sales Lain')->assertSee('KONSUMEN LAIN')->assertDontSee('KONSUMEN LEMBAR');

    $halaman->call('pilihTampilan', 'tabel')->assertDontSeeHtml('class="mx-buku"');
});

it('menampilkan sumber lead konsumen di laporan dan unduhan Excel', function () {
    $spr = sprMx(unitMx('MS', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN TIKTOK');
    $spr->prospectCustomer->update(['sumber' => 'TikTok']);

    expect(barisMx()['MS-01']->sumber)->toBe('TikTok');

    Livewire::test('pages::matrix.sistem')
        ->assertSee('Sumber Lead')
        ->assertSee('TikTok')
        ->call('sort', 'sumber')
        ->assertSet('sortBy', 'sumber')
        ->assertSee('KONSUMEN TIKTOK');

    $sheet = (new MatrixSistemExport($this->proyek))->spreadsheet()->getSheetByName('MIKRO');
    $kolomSumber = collect($sheet->rangeToArray('AO1:AO40', null, false, false))->flatten()->filter()->values()->all();

    expect($kolomSumber)->toContain('SUMBER LEAD')->toContain('TikTok');
});

it('menyaring Sumber Lead, Cara Bayar, dan Bank, dengan label filter aktif yang bisa dihapus', function () {
    $tiktok = sprMx(unitMx('MF', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN TIKTOK');
    $tiktok->prospectCustomer->update(['sumber' => 'TikTok']);
    SprPemberkasan::create(['spr_id' => $tiktok->id, 'bank_kode' => 'CBN']);
    $tunai = sprMx(unitMx('MF', '2', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN TUNAI', ['jenis_pembayaran' => 'cash', 'nilai_kpr' => 0]);
    SprPemberkasan::create(['spr_id' => $tunai->id, 'bank_kode' => 'BSN']);

    Livewire::test('pages::matrix.sistem')
        ->set('sumber', 'TikTok')
        ->assertSee('KONSUMEN TIKTOK')
        ->assertDontSee('KONSUMEN TUNAI')
        ->assertSee('Sumber: TikTok')
        ->call('hapusFilter', 'sumber')
        ->assertSet('sumber', '')
        ->assertSee('KONSUMEN TUNAI')
        ->set('bank', 'BSN')
        ->assertSee('KONSUMEN TUNAI')
        ->assertDontSee('KONSUMEN TIKTOK')
        ->assertSee('Bank: BSN')
        ->call('bersihkan')
        ->set('caraBayar', 'KPR')
        ->assertSee('KONSUMEN TIKTOK')
        ->assertDontSee('KONSUMEN TUNAI')
        ->assertSee('Cara Bayar: KPR');
});

it('menghitung filter di panel Filter lainnya; rentang progres termasuk filter utama', function () {
    $halaman = Livewire::test('pages::matrix.sistem');

    expect($halaman->instance()->jumlahFilterLain())->toBe(0)
        ->and($halaman->instance()->filterAktif())->toBe([]);

    $halaman->set('progMin', '90')->set('caraBayar', 'CASH')->set('sales', 'Sales Matrix');

    expect($halaman->instance()->jumlahFilterLain())->toBe(2)
        ->and(collect($halaman->instance()->filterAktif())->pluck('label')->all())->toBe(['Sales: Sales Matrix', 'Progres: 90–100%', 'Cara Bayar: CASH']);

    $halaman->call('hapusFilter', 'progres');

    expect($halaman->get('progMin'))->toBe('80')
        ->and($halaman->instance()->jumlahFilterLain())->toBe(2);
});

it('menjabarkan UM dan biaya tambahan, lalu menghitung persen dan sisa dari keduanya', function () {
    // CC-26: UM 15 jt + biaya tambahan 5 jt; konsumen menyetor 18,5 jt seluruhnya sebagai UTJ/UM.
    $setorUm = sprMx(unitMx('MB', '1', ['lot' => 1, 'progres_fisik' => 100, 'biaya_tambahan' => 5_000_000]), 'KONSUMEN SETOR UM', ['um_net' => 15_000_000]);
    SprRealisasiPembayaran::create(['spr_id' => $setorUm->id, 'jenis' => 'bf', 'tanggal_bayar' => '2026-09-03', 'jumlah' => 500_000, 'nomor_kwitansi' => 'MB1A']);
    SprRealisasiPembayaran::create(['spr_id' => $setorUm->id, 'jenis' => 'um', 'tanggal_bayar' => '2026-10-03', 'jumlah' => 18_000_000, 'nomor_kwitansi' => 'MB1B']);

    // DD-05: UM 15 jt + biaya tambahan 14 jt; 19 jt masuk sebagai UM dan 10 jt di buku biaya tambahan.
    $pas = sprMx(unitMx('MB', '2', ['lot' => 1, 'progres_fisik' => 100, 'biaya_tambahan' => 14_000_000]), 'KONSUMEN PAS', ['um_net' => 15_000_000]);
    SprRealisasiPembayaran::create(['spr_id' => $pas->id, 'jenis' => 'um', 'tanggal_bayar' => '2026-10-03', 'jumlah' => 19_000_000, 'nomor_kwitansi' => 'MB2A']);
    BiayaTambahanRealisasi::create(['rumah_id' => $pas->rumah_id, 'spr_id' => $pas->id, 'tanggal_bayar' => '2026-09-02', 'nomor_kuitansi' => 'BT-MB2', 'jumlah' => 10_000_000, 'metode' => 'transfer']);

    $b = barisMx();

    expect($b['MB-01'])->toMatchArray(['total_um' => 15_000_000.0, 'biaya_tambahan' => 5_000_000.0, 'akumulasi_um' => 18_500_000.0, 'bt_masuk' => 0.0])
        ->and((float) $b['MB-01']->persen_um)->toBe(0.925)
        ->and((float) $b['MB-01']->sisa_um)->toBe(1_500_000.0)
        ->and((float) $b['MB-02']->bt_masuk)->toBe(10_000_000.0)
        ->and((float) $b['MB-02']->persen_um)->toBe(1.0)
        ->and((float) $b['MB-02']->sisa_um)->toBe(0.0);

    Livewire::test('pages::matrix.sistem')
        ->assertSee('Biaya Tambahan')
        ->assertSee('BT Masuk')
        ->assertSee('93%');
});

it('menampilkan nama promo yang dipakai SPR di laporan dan Excel', function () {
    $promo = PromoPenjualan::create([
        'proyek_id' => $this->proyek->id, 'nama' => 'Promo Gulung Rezeki', 'jenis' => 'um',
        'berlaku_mulai' => '2026-09-01', 'berlaku_sampai' => '2026-09-30', 'potongan_um' => 1_000_000,
    ]);
    sprMx(unitMx('MP', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN PROMO', ['promo_penjualan_id' => $promo->id]);

    expect(barisMx()['MP-01']->promo)->toBe('Promo Gulung Rezeki');

    Livewire::test('pages::matrix.sistem')->assertSee('Promo Gulung Rezeki');

    $sheet = (new MatrixSistemExport($this->proyek))->spreadsheet()->getSheetByName('MIKRO');
    $kolom = collect($sheet->rangeToArray('AP1:AP40', null, false, false))->flatten()->filter()->values()->all();

    expect($kolom)->toContain('PROMO')->toContain('Promo Gulung Rezeki');
});

it('menyaring unit menurut promo, termasuk yang tanpa promo', function () {
    $promo = PromoPenjualan::create([
        'proyek_id' => $this->proyek->id, 'nama' => 'Promo Gulung Rezeki', 'jenis' => 'um',
        'berlaku_mulai' => '2026-09-01', 'berlaku_sampai' => '2026-09-30', 'potongan_um' => 1_000_000,
    ]);
    sprMx(unitMx('MQ', '1', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN PAKAI PROMO', ['promo_penjualan_id' => $promo->id]);
    sprMx(unitMx('MQ', '2', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN TANPA PROMO');

    $halaman = Livewire::test('pages::matrix.sistem')
        ->set('promo', 'Promo Gulung Rezeki')
        ->assertSee('KONSUMEN PAKAI PROMO')
        ->assertDontSee('KONSUMEN TANPA PROMO')
        ->assertSee('Promo: Promo Gulung Rezeki')
        ->set('promo', '-')
        ->assertSee('KONSUMEN TANPA PROMO')
        ->assertDontSee('KONSUMEN PAKAI PROMO')
        ->assertSee('Promo: Tanpa promo');

    expect($halaman->instance()->jumlahFilterLain())->toBe(1);

    $halaman->call('hapusFilter', 'promo')->assertSet('promo', '')->assertSee('KONSUMEN PAKAI PROMO');
});

it('menampilkan data per tahap bergaya ERP, judul kolom berkelompok, kolom kosong disembunyikan', function () {
    $spr = sprMx(unitMx('MT', '1', ['lot' => 2, 'progres_fisik' => 100]), 'KONSUMEN TAHAP');
    SprPemberkasan::create(['spr_id' => $spr->id, 'bm_tanggal' => '2026-09-10', 'wcr_tanggal' => '2026-09-20', 'sp3k_tanggal' => '2026-10-01']);

    $halaman = Livewire::test('pages::matrix.sistem')
        ->call('pilihTampilan', 'tahap')
        ->assertSet('tampilan', 'tahap')
        ->assertSeeInOrder(['TERBIT SP3K', 'Uang Muka', 'Admin KPR', 'WCR', 'SP3K', 'KONSUMEN TAHAP', 'MT-01'])
        ->assertDontSeeHtml('class="mx-buku"')
        // Sistem tidak mengisi Sikumbang dan AJB Notaris — kolomnya tidak ikut tampil.
        ->assertDontSee('Sikumbang')
        ->assertDontSee('Ajb Notaris');

    expect($halaman->html())->toContain('>01/10/26<');
});
