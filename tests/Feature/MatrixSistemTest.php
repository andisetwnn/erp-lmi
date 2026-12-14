<?php

use App\Exports\MatrixSistemExport;
use App\Models\Master\Booking;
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
use App\Services\MatrixImportService;
use App\Services\MatrixSistemService;
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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

it('mengunduh Excel bersusunan Matrix yang bisa dibaca ulang pembaca Matrix', function () {
    $sp3k = sprMx(unitMx('MU', '1', ['lot' => 2, 'progres_fisik' => 100]), 'KONSUMEN SP3K');
    SprPemberkasan::create(['spr_id' => $sp3k->id, 'bm_tanggal' => '2026-09-10', 'wcr_tanggal' => '2026-09-20', 'sp3k_tanggal' => '2026-10-01']);
    SprRealisasiPembayaran::create(['spr_id' => $sp3k->id, 'jenis' => 'um', 'tanggal_bayar' => '2026-10-05', 'jumlah' => 4_000_000, 'nomor_kwitansi' => 'MU1']);
    sprMx(unitMx('MU', '2'), 'KONSUMEN NON LOT');
    sprMx(unitMx('MU', '3', ['lot' => 1, 'progres_fisik' => 100]), 'KONSUMEN AKAD', ['status' => 'akad']);

    Livewire::test('pages::matrix.sistem')->call('unduhExcel')->assertFileDownloaded();

    $buku = (new MatrixSistemExport($this->proyek))->spreadsheet();
    expect($buku->getSheetNames())->toBe(['MIKRO', 'MAKRO A', 'MAKRO B', 'NON LOT', 'SUDAH AKAD']);

    $path = tempnam(sys_get_temp_dir(), 'mxs').'.xlsx';
    (new Xlsx($buku))->save($path);
    app(MatrixImportService::class)->impor($path, 'MATRIX SISTEM.xlsx');
    @unlink($path);

    $baca = fn (string $nama) => MatrixUnit::where('nama', $nama)->first();

    expect($baca('KONSUMEN SP3K')->kategori)->toBe('mikro')
        ->and($baca('KONSUMEN SP3K')->seksi)->toBe('TERBIT SP3K')
        ->and($baca('KONSUMEN SP3K')->sp3k->toDateString())->toBe('2026-10-01')
        ->and((float) $baca('KONSUMEN SP3K')->akumulasi_um)->toBe(4_000_000.0)
        ->and((float) $baca('KONSUMEN SP3K')->progres)->toBe(100.0)
        ->and($baca('KONSUMEN NON LOT')->kategori)->toBe('non_lot')
        ->and($baca('KONSUMEN AKAD')->kategori)->toBe('akad');
});
