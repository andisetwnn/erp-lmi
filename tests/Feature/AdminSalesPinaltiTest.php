<?php

use App\Models\Master\Bank;
use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\SprRealisasiPembayaran;
use App\Models\Master\TipeRumah;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Admin Sales (10 Des 2026): potongan promo tertulis sebagai Diskon UM di SPR,
 * Biaya Pinalti (ganti nama, pindah kavling) dicatat di detail SPR dengan kuitansi
 * seri UM, dan kuitansi cicilan yang melunasi UM bertuliskan Pelunasan Uang Muka.
 */
beforeEach(function () {
    $this->seed();

    $proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $proyek->id)->first();
    $sales = Sales::create([
        'kode' => 'SLS-PN', 'nama' => 'Sales Pinalti', 'is_aktif' => true,
        'dbos_username' => 'sales-pn', 'dbos_password' => 'rahasia123',
    ]);
    $rumah = Rumah::create([
        'proyek_id' => $proyek->id, 'tipe_rumah_id' => $tipe->id,
        'blok' => 'PN', 'nomor_unit' => '7', 'status' => 'terjual',
    ]);
    $prospect = ProspectCustomer::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'nama_lengkap' => 'Konsumen Pinalti',
        'nik' => '3200000000000777', 'hp' => '628100000777', 'sumber' => 'Walk-in', 'status' => 'finish',
    ]);
    $booking = Booking::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);
    $this->spr = Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $sales->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/12/00777',
        'tanggal_spr' => now()->subMonth(), 'harga_jual' => 198_000_000, 'total_harga' => 198_000_000,
        'um_net' => 4_000_000, 'utj_nominal' => 1_000_000, 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
    ]);

    $this->adminSales = User::factory()->create();
    $this->adminSales->assignRole('admin-sales');
});

function bayarSk(string $jenis, string $tanggal, int $jumlah, string $nomor): SprRealisasiPembayaran
{
    return SprRealisasiPembayaran::create([
        'spr_id' => test()->spr->id, 'jenis' => $jenis, 'tanggal_bayar' => $tanggal, 'jumlah' => $jumlah,
        'nomor_kwitansi' => $nomor, 'metode' => 'transfer',
    ]);
}

function kuitansiSk(SprRealisasiPembayaran $r)
{
    return test()->actingAs(test()->adminSales)->get(route('marketing.spr.kuitansi', [test()->spr->id, $r->id]));
}

// ── Diskon UM ──

it('menuliskan potongan promo sebagai Diskon UM di SPR', function () {
    // UTJ 1 juta, konsumen hanya membayar 100 ribu: Diskon UM 900 ribu.
    $this->spr->update(['promo_potongan_utj' => 900_000]);

    $this->actingAs($this->adminSales)->get(route('marketing.spr.print', $this->spr->id))
        ->assertOk()
        ->assertSeeInOrder(['Diskon UM', '900.000', 'UTJ']);
});

it('membiarkan Diskon UM kosong bila tanpa promo', function () {
    $html = $this->actingAs($this->adminSales)->get(route('marketing.spr.print', $this->spr->id))->assertOk()->getContent();

    $baris = substr($html, strpos($html, 'Diskon UM'), 400);
    expect($baris)->not->toMatch('/\d{3}\.\d{3}/');
});

// ── Kuitansi pelunasan UM ──

it('menulis Pelunasan Uang Muka pada kuitansi yang melunasi UM', function () {
    bayarSk('bf', '2026-11-01', 1_000_000, '00901');
    $umPertama = bayarSk('um', '2026-11-15', 1_500_000, '00902');
    $umKedua = bayarSk('um', '2026-12-01', 1_500_000, '00903');

    kuitansiSk($umPertama)->assertOk()->assertSee('UANG MUKA (UM) KE-1')->assertDontSee('PELUNASAN UANG MUKA');
    kuitansiSk($umKedua)->assertOk()->assertSee('PELUNASAN UANG MUKA');
});

it('menghitung pelunasan dari UM setelah potongan promo', function () {
    $this->spr->update(['promo_potongan_utj' => 500_000]);
    bayarSk('bf', '2026-11-01', 500_000, '00901');
    $um = bayarSk('um', '2026-11-15', 3_000_000, '00902');

    expect($um->fresh()->adalahPelunasanUm())->toBeTrue();
});

it('tidak menulis pelunasan selama UM belum lunas', function () {
    $um = bayarSk('um', '2026-11-15', 1_000_000, '00902');

    expect($um->fresh()->adalahPelunasanUm())->toBeFalse();
});

// ── Biaya Pinalti ──

it('mencatat biaya ganti nama dengan nomor kuitansi seri UM', function () {
    bayarSk('um', '2026-11-15', 1_000_000, '00950');

    Livewire::actingAs($this->adminSales)
        ->test('pages::marketing.spr-show', ['id' => $this->spr->id])
        ->set('activeTab', 'rincian')
        ->call('openTambahPinalti')
        ->set('pinaltiJenis', 'ganti_nama')
        ->set('pinaltiJumlah', '500000')
        ->set('pinaltiMetode', 'transfer')
        ->set('pinaltiBankId', (string) Bank::create(['nama' => 'Bank Central Asia (BCA)'])->id)
        ->call('simpanPinalti')
        ->assertHasNoErrors();

    $pinalti = SprRealisasiPembayaran::where('jenis', 'ganti_nama')->sole();

    expect($pinalti->nomor_kwitansi)->toBe('00951')
        ->and((float) $pinalti->jumlah)->toBe(500_000.0)
        ->and($pinalti->input_by_user_id)->toBe($this->adminSales->id);

    Livewire::actingAs($this->adminSales)
        ->withQueryParams(['tab' => 'rincian'])
        ->test('pages::marketing.spr-show', ['id' => $this->spr->id])
        ->assertSee('Biaya Pinalti')
        ->assertSee('00951');

    kuitansiSk($pinalti)->assertOk()->assertSee('BIAYA GANTI NAMA');
});

it('tidak menghitung biaya pinalti sebagai uang muka', function () {
    bayarSk('um', '2026-11-15', 1_000_000, '00950');
    bayarSk('pindah_kavling', '2026-11-20', 1_000_000, '00951');

    $spr = $this->spr->fresh(['realisasiPembayaran']);

    expect((float) $spr->realisasiPembayaran->where('jenis', 'um')->sum('jumlah'))->toBe(1_000_000.0)
        ->and(SprRealisasiPembayaran::where('nomor_kwitansi', '00950')->first()->adalahPelunasanUm())->toBeFalse();
});

it('mengubah biaya pinalti tanpa mengganti nomor kuitansi', function () {
    $p = bayarSk('pindah_kavling', '2026-11-20', 1_000_000, '00951');

    Livewire::actingAs($this->adminSales)
        ->test('pages::marketing.spr-show', ['id' => $this->spr->id])
        ->call('openEditPinalti', $p->id)
        ->assertSet('pinaltiJenis', 'pindah_kavling')
        ->set('pinaltiJumlah', '1500000')
        ->set('pinaltiBankId', (string) Bank::create(['nama' => 'Bank Central Asia (BCA)'])->id)
        ->call('simpanPinalti')
        ->assertHasNoErrors();

    expect((float) $p->fresh()->jumlah)->toBe(1_500_000.0)
        ->and($p->fresh()->nomor_kwitansi)->toBe('00951');
});

it('meminta alasan saat menghapus biaya pinalti', function () {
    $p = bayarSk('pindah_kavling', '2026-11-20', 1_000_000, '00951');

    $halaman = Livewire::actingAs($this->adminSales)
        ->test('pages::marketing.spr-show', ['id' => $this->spr->id])
        ->call('openHapusPinalti', $p->id)
        ->call('hapusPinalti')
        ->assertHasErrors('pinaltiHapusAlasan');

    expect($p->fresh())->not->toBeNull();

    $halaman->set('pinaltiHapusAlasan', 'salah input')->call('hapusPinalti')->assertHasNoErrors();

    expect($p->fresh())->toBeNull();
});

it('menolak pencatatan biaya pinalti oleh peran tanpa izin', function () {
    $kpr = User::factory()->create();
    $kpr->assignRole('admin-kpr');

    Livewire::actingAs($kpr)
        ->test('pages::marketing.spr-show', ['id' => $this->spr->id])
        ->call('openTambahPinalti')
        ->assertForbidden();
});

it('menolak biaya pinalti pada SPR yang dibatalkan', function () {
    $this->spr->update(['status' => 'cancelled']);

    Livewire::actingAs($this->adminSales)
        ->test('pages::marketing.spr-show', ['id' => $this->spr->id])
        ->call('openTambahPinalti')
        ->assertForbidden();
});
