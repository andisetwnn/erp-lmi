<?php

use App\Models\Master\Booking;
use App\Models\Master\Perusahaan;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\SprTerminPembayaran;
use App\Models\Master\TipeRumah;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Biaya tambahan unit (14 Des 2026): Surat Pernyataan konsumen dan SPR Lembar Kedua
 * (jadwal termin 4 angsuran) dicetak dari bagian Biaya Tambahan di detail SPR, dengan
 * Pihak Kedua & rekeningnya dari Master Perusahaan.
 */
beforeEach(function () {
    $this->seed();

    $proyek = Proyek::first();
    $proyek->update(['kota_kabupaten' => 'Bogor']);
    $tipe = TipeRumah::where('proyek_id', $proyek->id)->first();
    $tipe->update(['luas_bangunan' => 30, 'luas_tanah' => 60]);
    $this->sales = $sales = Sales::create([
        'kode' => 'SLS-BT', 'nama' => 'Sales Retaining', 'is_aktif' => true,
        'dbos_username' => 'sales-bt', 'dbos_password' => 'rahasia123',
    ]);
    $this->rumah = Rumah::create([
        'proyek_id' => $proyek->id, 'tipe_rumah_id' => $tipe->id,
        'blok' => 'DB', 'nomor_unit' => '11', 'status' => 'terjual', 'biaya_tambahan' => 17_000_000,
    ]);
    $prospect = ProspectCustomer::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'nama_lengkap' => 'Konsumen Retaining',
        'nik' => '3200000000000888', 'hp' => '6281213903458', 'sumber' => 'Walk-in', 'status' => 'finish',
        'alamat' => 'Dk Sudikampir RT008/001', 'kota_nama' => 'Kebumen',
    ]);
    $booking = Booking::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $this->rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);
    $this->spr = Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $sales->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $this->rumah->id, 'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/12/00888',
        'tanggal_spr' => now()->subMonth(), 'harga_jual' => 198_000_000, 'total_harga' => 198_000_000,
        'um_net' => 4_000_000, 'utj_nominal' => 1_000_000, 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
    ]);

    Perusahaan::first()->update([
        'uraian_biaya_tambahan' => 'pekerjaan retaining wall',
        'pihak_kedua_nama' => 'PT Delta Cakung Intisejahtera',
        'pihak_kedua_alamat' => 'Jl. Raya Penggilingan RT 007/008, Cakung, Jakarta Timur',
        'pihak_kedua_telepon' => '0811-1355-988',
        'pihak_kedua_bank' => 'Bank BTN Cabang Ciputat',
        'pihak_kedua_no_rekening' => '00044.01.88.000694.5',
    ]);

    $this->adminSales = User::factory()->create();
    $this->adminSales->assignRole('admin-sales');
});

function cetakBt()
{
    return test()->actingAs(test()->adminSales)->get(route('marketing.spr.biaya-tambahan.cetak', test()->spr->id));
}

it('mencetak surat pernyataan dan SPR Lembar Kedua dalam satu cetakan dua lembar', function () {
    cetakBt()
        ->assertOk()
        ->assertSeeInOrder(['SURAT PERNYATAAN', 'SPR LEMBAR KEDUA']);
});

it('menulis konsumen sebagai Pihak Pertama dan Pihak Kedua dari master perusahaan di surat pernyataan', function () {
    cetakBt()
        ->assertOk()
        ->assertSeeInOrder(['Pihak Pertama', 'Konsumen Retaining', 'Dk Sudikampir RT008/001', 'Kebumen', '0812-1390-3458'])
        ->assertSeeInOrder(['Pihak Kedua', 'PT Delta Cakung Intisejahtera', 'Jl. Raya Penggilingan', '0811-1355-988'])
        ->assertSeeInOrder(['tipe 30/60', 'Grha Aryana', 'pekerjaan retaining wall', 'DB-11', 'Rp 17.000.000,-'])
        ->assertSee('Bogor, ', false)
        ->assertSeeInOrder(['Bank BTN Cabang Ciputat', '00044.01.88.000694.5']);
});

it('menulis SPR Lembar Kedua dengan biaya tambahan dibagi empat angsuran bertanggal sama dengan angsuran UM', function () {
    foreach ([1 => '2026-09-18', 2 => '2026-10-18', 3 => '2026-11-18', 4 => '2026-12-18'] as $urutan => $tanggal) {
        SprTerminPembayaran::create(['spr_id' => $this->spr->id, 'jenis' => 'um', 'urutan' => $urutan, 'tanggal_jadwal' => $tanggal, 'jumlah_jadwal' => 2_250_000]);
    }

    cetakBt()
        ->assertOk()
        ->assertSeeInOrder(['SPR LEMBAR KEDUA', 'JADWAL (TERMIN) PEMBAYARAN', 'DB-11', 'Konsumen Retaining'])
        ->assertSeeInOrder(['Biaya pekerjaan retaining wall', 'Rp 17.000.000,-'])
        ->assertSeeInOrder([
            '18/09/2026', 'ANGSURAN 1', '4.250.000', '18/10/2026', 'ANGSURAN 2', '4.250.000',
            '18/11/2026', 'ANGSURAN 3', '4.250.000', '18/12/2026', 'ANGSURAN 4', '4.250.000', 'TOTAL', '17.000.000',
        ])
        ->assertSeeInOrder(['KONSUMEN', 'MARKETING', 'Sales Retaining'])
        ->assertSee('00044.01.88.000694.5');
});

it('memakai aturan jadwal UM untuk angsuran yang tidak punya pasangan angsuran UM', function () {
    // UM sekali bayar: hanya angsuran UM ke-1. Sisanya mengikuti aturan jadwal UM dari tanggal UTJ.
    $this->spr->update(['utj_tanggal_transaksi' => '2026-09-03']);
    SprTerminPembayaran::create(['spr_id' => $this->spr->id, 'jenis' => 'um', 'urutan' => 1, 'tanggal_jadwal' => '2026-09-20', 'jumlah_jadwal' => 9_000_000]);

    $jadwal = $this->spr->fresh()->jadwalBiayaTambahan();

    expect(array_map(fn ($a) => $a['tanggal']->toDateString(), $jadwal))->toBe(['2026-09-20', '2026-10-18', '2026-11-18', '2026-12-18'])
        ->and(array_column($jadwal, 'jumlah'))->toBe([4_250_000.0, 4_250_000.0, 4_250_000.0, 4_250_000.0]);
});

it('menaruh sisa pembagian di angsuran terakhir supaya totalnya tepat', function () {
    $this->rumah->update(['biaya_tambahan' => 10_000_001]);

    expect($this->rumah->fresh()->angsuranBiayaTambahan())->toBe([2_500_000.0, 2_500_000.0, 2_500_000.0, 2_500_001.0]);
});

it('tidak mencetak bila unit tidak punya biaya tambahan', function () {
    $this->rumah->update(['biaya_tambahan' => null]);

    cetakBt()->assertNotFound();
});

it('menampilkan tombol cetak di bagian biaya tambahan detail SPR', function () {
    Livewire::actingAs($this->adminSales)
        ->test('pages::marketing.spr-show', ['id' => $this->spr->id])
        ->set('activeTab', 'rincian')
        ->assertSee('Cetak Surat Pernyataan &amp; Lembar Kedua', false)
        ->assertSee(route('marketing.spr.biaya-tambahan.cetak', $this->spr->id), false);
});

it('menyimpan Pihak Kedua biaya tambahan di Master Perusahaan', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super-admin');
    $perusahaan = Perusahaan::first();

    Livewire::actingAs($admin)
        ->test('pages::master.perusahaan')
        ->call('edit', $perusahaan->id)
        ->assertSet('pihak_kedua_nama', 'PT Delta Cakung Intisejahtera')
        ->set('alamat', 'Jampang, Gunung Sindur, Bogor')
        ->set('no_telepon', '081196961402')
        ->set('pihak_kedua_bank', 'Bank BTN Cabang Cikokol')
        ->set('pihak_kedua_no_rekening', '00044.01.88.000999.1')
        ->call('save')
        ->assertHasNoErrors();

    expect($perusahaan->fresh())
        ->pihak_kedua_bank->toBe('Bank BTN Cabang Cikokol')
        ->pihak_kedua_no_rekening->toBe('00044.01.88.000999.1')
        ->uraian_biaya_tambahan->toBe('pekerjaan retaining wall');
});

it('menyediakan unduhan PDF surat pernyataan dan lembar kedua di detail SPR DBOS', function () {
    SprTerminPembayaran::create(['spr_id' => $this->spr->id, 'jenis' => 'um', 'urutan' => 1, 'tanggal_jadwal' => '2026-09-18', 'jumlah_jadwal' => 2_250_000]);

    Livewire::actingAs($this->sales, 'sales')
        ->test('pages::dbos.spr.show', ['id' => $this->spr->id])
        ->assertSee('Biaya Tambahan Unit')
        ->assertSee('Pekerjaan retaining wall · DB-11')
        ->assertSee('18 Sep 2026')
        ->assertSee('Unduh PDF Surat Pernyataan &amp; Lembar Kedua', false)
        ->call('unduhBiayaTambahan')
        ->assertFileDownloaded('Biaya Tambahan DB-11.pdf');
});

it('tidak menampilkan kartu biaya tambahan di DBOS bila unit tidak punya biaya tambahan', function () {
    $this->rumah->update(['biaya_tambahan' => null]);

    Livewire::actingAs($this->sales, 'sales')
        ->test('pages::dbos.spr.show', ['id' => $this->spr->id])
        ->assertDontSee('Biaya Tambahan Unit')
        ->assertDontSee('Unduh PDF Surat Pernyataan', false);
});
