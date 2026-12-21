<?php

use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\SprPemberkasan;
use App\Models\Master\TipeRumah;
use App\Models\User;
use App\Services\SiteplanService;
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Siteplan penjualan (17 Des 2026): kavling diwarnai tersedia / terjual belum akad /
 * sudah akad / belum dirilis, untuk siapa pun yang bisa membuka Laporan Matrix.
 */
beforeEach(function () {
    $this->seed();
    Storage::fake('public');

    $this->proyek = Proyek::first();
    $this->proyek->update(['siteplan' => UploadedFile::fake()->image('siteplan.png', 1000, 800)->store('proyek-siteplan', 'public')]);
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->sales = Sales::create(['kode' => 'SLS-SP', 'nama' => 'Sales Siteplan', 'is_aktif' => true,
        'dbos_username' => 'sales-sp', 'dbos_password' => 'rahasia123']);

    $this->direktur = User::factory()->create();
    $this->direktur->assignRole('direktur');
    $this->actingAs($this->direktur);
    session([ProyekAktif::SESI => $this->proyek->id]);
});

function unitSp(string $nomor, array $isi = []): Rumah
{
    return Rumah::create($isi + [
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => 'SP', 'nomor_unit' => $nomor, 'status' => 'terjual',
        'siteplan_points' => [[10, 10], [20, 10], [20, 30], [10, 30]],
    ]);
}

function sprSp(Rumah $rumah, string $nama, array $isi = []): Spr
{
    $prospect = ProspectCustomer::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'nama_lengkap' => $nama, 'hp' => '628100008888', 'sumber' => 'Walk-in', 'status' => 'finish',
    ]);
    $booking = Booking::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    return Spr::create($isi + [
        'booking_id' => $booking->id, 'sales_id' => test()->sales->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/12/SP'.$rumah->id,
        'tanggal_spr' => '2026-09-01', 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
        'harga_jual' => 198_000_000, 'total_harga' => 198_000_000, 'nilai_kpr' => 179_000_000, 'um_net' => 10_000_000,
    ]);
}

/** @return array<string, array<string, mixed>> */
function unitSiteplan(): array
{
    return collect(app(SiteplanService::class)->unit(test()->proyek->id, 1000, 800))->keyBy('kode')->all();
}

it('menggolongkan kavling menurut keadaan penjualannya', function () {
    sprSp(unitSp('1'), 'KONSUMEN AKAD', ['status' => 'akad', 'tgl_akad' => '2026-11-03']);
    $kpr = sprSp(unitSp('2', ['lot' => 6, 'progres_fisik' => 87.27]), 'KONSUMEN KPR');
    SprPemberkasan::create(['spr_id' => $kpr->id, 'bank_kode' => 'BSN', 'bm_tanggal' => '2026-09-10',
        'wcr_tanggal' => '2026-09-20', 'sp3k_tanggal' => '2026-10-01']);
    sprSp(unitSp('3'), 'KONSUMEN TUNAI', ['jenis_pembayaran' => 'cash_bertahap', 'nilai_kpr' => 0]);
    unitSp('4', ['status' => 'available']);
    unitSp('5', ['status' => 'draft']);
    // SPR yang sudah batal tidak lagi memegang unit — kavlingnya kembali tersedia.
    sprSp(unitSp('6', ['status' => 'available']), 'KONSUMEN BATAL', ['status' => 'cancelled']);

    $u = unitSiteplan();

    expect(array_map(fn ($x) => $x['kategori'], $u))->toBe([
        'SP-01' => 'akad', 'SP-02' => 'terjual', 'SP-03' => 'terjual',
        'SP-04' => 'tersedia', 'SP-05' => 'draft', 'SP-06' => 'tersedia',
    ])
        ->and($u['SP-01']['tanggal_akad'])->toBe('03 Nov 2026')
        ->and([$u['SP-02']['konsumen'], $u['SP-02']['bayar'], $u['SP-02']['tahap'], $u['SP-02']['progres'], $u['SP-02']['lot']])
        ->toBe(['KONSUMEN KPR', 'KPR BSN', 'SP3K terbit', '87,27', 6])
        ->and([$u['SP-03']['bayar'], $u['SP-03']['tahap']])->toBe(['Tunai bertahap', 'Tunai'])
        ->and($u['SP-06']['konsumen'])->toBeNull();
});

it('mengubah titik persen menjadi piksel gambar, termasuk pemetaan kotak lama', function () {
    unitSp('1');
    unitSp('2', ['siteplan_points' => null, 'siteplan_x' => 50, 'siteplan_y' => 50, 'siteplan_w' => 10, 'siteplan_h' => 5]);
    unitSp('3', ['siteplan_points' => null]);

    $u = unitSiteplan();

    expect($u['SP-01']['titik'])->toBe('100,80 200,80 200,240 100,240')
        ->and([$u['SP-01']['label_x'], $u['SP-01']['label_y']])->toBe([150.0, 160.0])
        ->and($u['SP-02']['titik'])->toBe('500,400 600,400 600,440 500,440')
        ->and($u['SP-03']['titik'])->toBeNull()
        ->and($u['SP-01']['sisi'])->toBe(100.0)
        // Kotak blok untuk perbesaran saat diketuk: gabungan semua kavling yang dipetakan.
        ->and(SiteplanService::kotak($u))->toBe([100.0, 80.0, 600.0, 440.0]);
});

it('menampilkan siteplan berwarna dengan jumlah tiap kelompok', function () {
    sprSp(unitSp('1'), 'KONSUMEN AKAD', ['status' => 'akad']);
    sprSp(unitSp('2'), 'KONSUMEN KPR');
    unitSp('3', ['status' => 'available']);
    unitSp('4', ['status' => 'available', 'siteplan_points' => null]);

    Livewire::test('pages::siteplan.index')
        ->assertOk()
        ->assertSeeHtml('class="sp-u sp-akad"')
        ->assertSeeHtml('class="sp-u sp-terjual"')
        ->assertSeeHtml('class="sp-u sp-tersedia"')
        ->assertSeeHtml('data-blok="SP"')
        ->assertSee('KONSUMEN KPR')
        ->assertSee('1 unit belum ada di peta');
});

it('menyaring kavling per LOT: jumlah tiap LOT, unit di luar LOT terpilih diredupkan', function () {
    sprSp(unitSp('1', ['lot' => 5]), 'KONSUMEN AKAD', ['status' => 'akad']);
    unitSp('2', ['lot' => 5, 'status' => 'available']);
    unitSp('3', ['lot' => 12, 'status' => 'available']);
    unitSp('4', ['status' => 'available']);

    $halaman = Livewire::test('pages::siteplan.index');
    $lot = $halaman->viewData('daftarLot');

    // Urut angka (12 sesudah 5), unit tanpa LOT paling akhir.
    expect($lot->keys()->all())->toBe([5, 12, 'non'])
        ->and([$lot[5]['total'], $lot[5]['jumlah']])->toBe([2, ['akad' => 1, 'tersedia' => 1]])
        ->and($lot[5]['kotak'])->toBe([100.0, 80.0, 200.0, 240.0])
        ->and($lot['non']['total'])->toBe(1);

    $halaman->assertSeeHtml('data-lot="5"')
        ->assertSeeHtml('data-lot="non"')
        ->assertSeeHtml('[data-lot-pilih="5"] .sp-u:not([data-lot="5"])')
        ->assertSeeInOrder(['Semua', '5', '12', 'Non Lot']);
});

it('bisa dibuka siapa pun yang bisa membuka Laporan Matrix, dan ada tautannya di Dashboard Direksi', function () {
    $this->get(route('siteplan.index'))->assertOk()->assertSee('Siteplan');
    $this->get(route('dashboard.direksi'))->assertOk()->assertSee(route('siteplan.index'), false);

    $tanpaIzin = User::factory()->create();
    $this->actingAs($tanpaIzin)->get(route('siteplan.index'))->assertForbidden();
});

it('mengarahkan ke Mapping Siteplan bila proyek belum punya gambar', function () {
    $this->proyek->update(['siteplan' => null]);

    Livewire::test('pages::siteplan.index')
        ->assertSee('Proyek ini belum punya gambar siteplan');
});
