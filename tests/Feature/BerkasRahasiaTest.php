<?php

use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\TipeRumah;
use App\Models\User;
use App\Support\BerkasRahasia;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * KTP, tanda tangan, bukti transfer, dan SPR bermeterai di disk privat (audit keamanan
 * K2/T1, 27 Des 2026): hanya bisa dibuka lewat alamat bertanda tangan yang kedaluwarsa.
 */
beforeEach(function () {
    $this->seed();
    Storage::fake('public');
    Storage::fake('private');
});

it('menyajikan berkas rahasia hanya lewat alamat bertanda tangan', function () {
    BerkasRahasia::tulis('prospect-ktp/acak123.jpg', 'isi-ktp');

    $alamat = BerkasRahasia::url('prospect-ktp/acak123.jpg');

    expect($alamat)->toStartWith('/berkas/prospect-ktp/acak123.jpg?expires=');
    $this->get($alamat)->assertOk()->assertHeader('Cache-Control', 'max-age=3600, private');

    $this->get('/berkas/prospect-ktp/acak123.jpg')->assertForbidden();
    $this->get(str_replace('acak123', 'acak124', $alamat))->assertForbidden();
});

it('menolak alamat yang sudah kedaluwarsa', function () {
    BerkasRahasia::tulis('tanda-tangan/user/1-ttd.png', 'ttd');
    $alamat = BerkasRahasia::url('tanda-tangan/user/1-ttd.png');

    $this->travel(5)->hours();

    $this->get($alamat)->assertForbidden();
});

it('tidak menyajikan berkas privat di luar folder rahasia', function () {
    Storage::disk('private')->put('pembelian/bayar/1/bukti.pdf', 'rahasia-pembelian');

    expect(BerkasRahasia::url('pembelian/bayar/1/bukti.pdf'))->toBeNull()
        ->and(BerkasRahasia::url('prospect-ktp/../pembelian/bayar/1/bukti.pdf'))->toBeNull()
        ->and(BerkasRahasia::bolehDisajikan('/etc/passwd'))->toBeFalse();
});

it('menyematkan tanda tangan sebagai data gambar untuk dokumen yang dicetak PDF', function () {
    BerkasRahasia::tulis('konsumen-ttd/spr-1.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

    expect(BerkasRahasia::dataUri('konsumen-ttd/spr-1.png'))->toStartWith('data:image/png;base64,')
        ->and(BerkasRahasia::dataUri('konsumen-ttd/tidak-ada.png'))->toBeNull();
});

it('memindahkan berkas rahasia ke disk privat dengan nama acak dan memperbarui semua rujukan', function () {
    $publik = Storage::disk('public');
    $publik->put('prospect-ktp/3201000000001111.jpg', 'ktp-budi');
    $publik->put('tanda-tangan/user/7-1700000000.png', 'ttd-keuangan');
    $publik->put('customer/ktp/BUDI SANTOSO.pdf', 'pdf-sumber-impor');
    $publik->put('proyek/logo.png', 'logo');

    $proyek = Proyek::first();
    $sales = Sales::create(['kode' => 'SLS-BR', 'nama' => 'Sales Berkas', 'is_aktif' => true, 'dbos_username' => 'sales-br', 'dbos_password' => 'RahasiaSales123']);
    $prospek = ProspectCustomer::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'nama_lengkap' => 'BUDI SANTOSO',
        'hp' => '628120001111', 'sumber' => 'Walk-in', 'status' => 'prospect', 'foto_ktp' => 'prospect-ktp/3201000000001111.jpg',
    ]);
    $keuangan = User::factory()->create(['tanda_tangan_path' => 'tanda-tangan/user/7-1700000000.png']);

    $this->artisan('berkas:pindah-privat')->assertSuccessful();
    expect($prospek->fresh()->foto_ktp)->toBe('prospect-ktp/3201000000001111.jpg');

    $this->artisan('berkas:pindah-privat', ['--jalankan' => true])->assertSuccessful();

    $ktpBaru = $prospek->fresh()->foto_ktp;
    $ttdBaru = $keuangan->fresh()->tanda_tangan_path;
    $privat = Storage::disk('private');

    expect($ktpBaru)->toStartWith('prospect-ktp/')->not->toContain('3201000000001111')
        ->and($privat->get($ktpBaru))->toBe('ktp-budi')
        ->and($privat->get($ttdBaru))->toBe('ttd-keuangan')
        ->and($publik->exists('prospect-ktp/3201000000001111.jpg'))->toBeFalse()
        ->and($publik->exists('customer/ktp/BUDI SANTOSO.pdf'))->toBeFalse()
        ->and($privat->get('arsip-publik-lama/customer/ktp/BUDI SANTOSO.pdf'))->toBe('pdf-sumber-impor')
        ->and($publik->exists('proyek/logo.png'))->toBeTrue();

    // Diulang: tidak ada yang berubah lagi.
    $this->artisan('berkas:pindah-privat', ['--jalankan' => true])->assertSuccessful();
    expect($prospek->fresh()->foto_ktp)->toBe($ktpBaru);
});

it('memperbarui salinan alamat tanda tangan di SPR bersama alamat aslinya', function () {
    Storage::disk('public')->put('tanda-tangan/sales/3-1700000000.png', 'ttd-sales');
    $sales = Sales::create([
        'kode' => 'SLS-TT', 'nama' => 'Sales TTD', 'is_aktif' => true, 'dbos_username' => 'sales-tt',
        'dbos_password' => 'RahasiaSales123', 'tanda_tangan_path' => 'tanda-tangan/sales/3-1700000000.png',
    ]);
    $proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $proyek->id)->first();
    $rumah = Rumah::create(['proyek_id' => $proyek->id, 'tipe_rumah_id' => $tipe->id, 'blok' => 'BR', 'nomor_unit' => '1', 'status' => 'available']);
    $prospek = ProspectCustomer::create(['sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'nama_lengkap' => 'SITI', 'hp' => '628120002222', 'sumber' => 'Walk-in', 'status' => 'finish']);
    $booking = Booking::create(['sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'prospect_customer_id' => $prospek->id, 'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses']);
    $spr = Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $sales->id, 'prospect_customer_id' => $prospek->id, 'rumah_id' => $rumah->id,
        'kategori' => $tipe->kategori, 'nomor_spr' => 'SPR/2026/12/09999', 'tanggal_spr' => now(), 'harga_jual' => 198_000_000,
        'total_harga' => 198_000_000, 'um_net' => 15_000_000, 'utj_nominal' => 0, 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
        'ttd_sales_path' => 'tanda-tangan/sales/3-1700000000.png',
    ]);

    $this->artisan('berkas:pindah-privat', ['--jalankan' => true])->assertSuccessful();

    $baru = $sales->fresh()->tanda_tangan_path;
    expect($baru)->not->toBe('tanda-tangan/sales/3-1700000000.png')
        ->and($spr->fresh()->ttd_sales_path)->toBe($baru);
});
