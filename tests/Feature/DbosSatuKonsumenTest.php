<?php

use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\TempatKerja;
use App\Models\Master\TipeRumah;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Update DBOS 8 Des 2026: satu konsumen satu data per sales (NIK 16 digit),
 * satu konsumen satu SPR berjalan sampai akad, termin KPR bawaan 4, dan
 * kontak darurat menjadi syarat TTD, bukan syarat booking.
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->where('kategori', 'subsidi')->first()
        ?? TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->sales = Sales::create([
        'kode' => 'SLS-SK', 'nama' => 'Sales Satu', 'is_aktif' => true,
        'dbos_username' => 'sales-satu', 'dbos_password' => 'rahasia123',
    ]);
    $this->salesLain = Sales::create([
        'kode' => 'SLS-SK2', 'nama' => 'Sales Dua', 'is_aktif' => true,
        'dbos_username' => 'sales-dua', 'dbos_password' => 'rahasia123',
    ]);
});

function prospectSk(string $nama, string $nik, ?Sales $sales = null): ProspectCustomer
{
    return ProspectCustomer::create([
        'sales_id' => ($sales ?? test()->sales)->id, 'proyek_id' => test()->proyek->id,
        'nama_lengkap' => $nama, 'nik' => $nik, 'hp' => '6281200'.substr($nik, -6), 'sumber' => 'Walk-in',
        'status' => 'finish', 'bi_kol' => '1', 'bi_dbr' => 30,
    ]);
}

function unitSk(string $status = 'available'): Rumah
{
    return Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => 'SK', 'nomor_unit' => (string) (Rumah::where('blok', 'SK')->count() + 1), 'status' => $status,
    ]);
}

function sprSk(ProspectCustomer $p, string $status): Spr
{
    $rumah = unitSk('terjual');
    $booking = Booking::create([
        'sales_id' => $p->sales_id, 'proyek_id' => test()->proyek->id, 'prospect_customer_id' => $p->id,
        'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    return Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $p->sales_id, 'prospect_customer_id' => $p->id,
        'rumah_id' => $rumah->id, 'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/12/'.$rumah->id,
        'tanggal_spr' => now(), 'jenis_pembayaran' => 'kpr', 'status' => $status,
        'harga_jual' => 198_000_000, 'total_harga' => 198_000_000, 'um_net' => 15_000_000,
    ]);
}

function formBaruSk(string $nik, ?Sales $sales = null)
{
    return Livewire::actingAs(($sales ?? test()->sales)->fresh(), 'sales')
        ->test('pages::dbos.database.form')
        ->set('proyekId', (string) test()->proyek->id)
        ->set('namaLengkap', 'Konsumen Baru')
        ->set('hp', '81299990000')
        ->set('sumber', 'Walk-in')
        ->set('nik', $nik);
}

function pilihanBookingSk(?Sales $sales = null)
{
    return Livewire::actingAs(($sales ?? test()->sales)->fresh(), 'sales')
        ->test('pages::dbos.booking.form', ['id' => unitSk()->id])
        ->call('openPicker');
}

// ── NIK ──

it('menolak NIK yang bukan 16 digit angka', function () {
    formBaruSk('320100000000123')->call('save')->assertHasErrors(['nik' => 'digits']);
    formBaruSk('32010000000012AB')->call('save')->assertHasErrors(['nik' => 'digits']);
});

it('menyimpan NIK yang diketik dengan spasi sebagai angkanya saja', function () {
    formBaruSk('3201 0000 0000 1234')->call('save')->assertHasNoErrors();

    expect(ProspectCustomer::where('nama_lengkap', 'Konsumen Baru')->value('nik'))->toBe('3201000000001234');
});

it('menolak NIK yang sudah ada di data sales yang sama', function () {
    prospectSk('Konsumen Lama', '3201000000005555');

    formBaruSk('3201000000005555')->call('save')->assertHasErrors('nik')
        ->assertSee('sudah terdaftar di data Anda atas nama Konsumen Lama');

    expect(ProspectCustomer::where('nik', '3201000000005555')->count())->toBe(1);
});

it('tidak menghitung data yang sudah diarsip sebagai kembar', function () {
    prospectSk('Konsumen Lama', '3201000000005555')->update(['status' => 'archive']);

    formBaruSk('3201000000005555')->call('save')->assertHasNoErrors();
});

it('membolehkan NIK yang sama di data sales lain', function () {
    prospectSk('Konsumen Lama', '3201000000005555', test()->salesLain);

    formBaruSk('3201000000005555')->call('save')->assertHasNoErrors();

    expect(ProspectCustomer::where('nik', '3201000000005555')->count())->toBe(2);
});

it('tidak menganggap kembar saat menyimpan ulang data yang sama', function () {
    $p = prospectSk('Konsumen Lama', '3201000000005555');

    Livewire::actingAs($this->sales->fresh(), 'sales')
        ->test('pages::dbos.database.form', ['id' => $p->id])
        ->call('save')
        ->assertHasNoErrors('nik');
});

// ── Satu konsumen satu SPR berjalan ──

it('menyembunyikan konsumen yang SPR-nya belum akad dan menampilkannya lagi setelah akad', function () {
    $p = prospectSk('Konsumen Ber-SPR', '3201000000006666');
    $spr = sprSk($p, 'approved');

    expect(pilihanBookingSk()->viewData('prospects')->pluck('id'))->not->toContain($p->id);

    $spr->update(['status' => 'akad']);

    expect(pilihanBookingSk()->viewData('prospects')->pluck('id'))->toContain($p->id);
});

it('menampilkan lagi konsumen yang SPR-nya dibatalkan', function () {
    $p = prospectSk('Konsumen Batal', '3201000000007777');
    sprSk($p, 'cancelled');

    expect(pilihanBookingSk()->viewData('prospects')->pluck('id'))->toContain($p->id);
});

it('menyembunyikan salinan konsumen dengan NIK sama selama SPR salinan lainnya berjalan', function () {
    sprSk(prospectSk('Hidayat', '1610082710820004'), 'submitted');
    $salinanSendiri = prospectSk('Hidayat', '1610082710820004');
    $salinanSalesLain = prospectSk('Hidayat', '1610082710820004', test()->salesLain);

    expect(pilihanBookingSk()->viewData('prospects')->pluck('id'))->not->toContain($salinanSendiri->id)
        ->and(pilihanBookingSk(test()->salesLain)->viewData('prospects')->pluck('id'))->not->toContain($salinanSalesLain->id);
});

it('menolak booking konsumen yang SPR-nya masih berjalan walau dipaksa lewat pilihan', function () {
    $p = prospectSk('Konsumen Ber-SPR', '3201000000006666');
    sprSk($p, 'approved');
    $unit = unitSk();

    Livewire::actingAs($this->sales->fresh(), 'sales')
        ->test('pages::dbos.booking.form', ['id' => $unit->id])
        ->call('pickProspect', $p->id)
        ->assertSet('selectedProspectId', null)
        ->set('selectedProspectId', $p->id)
        ->call('save');

    expect(Booking::where('rumah_id', $unit->id)->count())->toBe(0);
});

it('tetap membolehkan booking konsumen tanpa kontak darurat', function () {
    $p = prospectSk('Konsumen Tanpa Kontak', '3201000000008888');
    $unit = unitSk();

    Livewire::actingAs($this->sales->fresh(), 'sales')
        ->test('pages::dbos.booking.form', ['id' => $unit->id])
        ->call('pickProspect', $p->id)
        ->call('save');

    expect(Booking::where('rumah_id', $unit->id)->where('prospect_customer_id', $p->id)->count())->toBe(1);
});

// ── Kontak darurat sebelum TTD ──

it('memasukkan SPR yang kontak darurat konsumennya kurang ke daftar tertahan', function () {
    $p = prospectSk('Konsumen Kurang Kontak', '3201000000009999');
    $p->update(['tempat_kerja_id' => TempatKerja::create(['nama' => 'PT Lengkap', 'alamat' => 'Jl. Kantor 1'])->id]);
    $p->kontakDarurat()->create(['nama' => 'Kontak 1', 'hubungan' => 'saudara', 'nomor_telepon' => '6281300000001']);
    $spr = sprSk($p, 'approved');

    expect(Spr::tertahanDataKonsumen()->pluck('id'))->toContain($spr->id)
        ->and($spr->fresh()->missingForKonsumenSigning())->toBe(['Kontak Darurat (min 2)']);

    $p->kontakDarurat()->create(['nama' => 'Kontak 2', 'hubungan' => 'orang_tua', 'nomor_telepon' => '6281300000002']);

    expect(Spr::tertahanDataKonsumen()->pluck('id'))->not->toContain($spr->id);
});

// ── Termin ──

it('memakai 4 termin sebagai bawaan SPR KPR', function () {
    $p = prospectSk('Konsumen Termin', '3201000000004444');
    $booking = Booking::create([
        'sales_id' => $this->sales->id, 'proyek_id' => $this->proyek->id, 'prospect_customer_id' => $p->id,
        'rumah_id' => unitSk('booking')->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'aktif',
    ]);

    Livewire::actingAs($this->sales->fresh(), 'sales')
        ->test('pages::dbos.spr.form', ['bookingId' => $booking->id])
        ->assertSet('jumlahTerminUm', 4)
        ->set('jenisPembayaran', 'cash_bertahap')
        ->set('jenisPembayaran', 'kpr')
        ->assertSet('jumlahTerminUm', 4);
});
