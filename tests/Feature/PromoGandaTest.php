<?php

use App\Models\Master\Booking;
use App\Models\Master\PromoPenjualan;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\SprPromo;
use App\Models\Master\TipeRumah;
use App\Models\Matrix\MatrixUnit;
use App\Models\User;
use App\Services\MatrixSistemService;
use App\Services\PromoPenjualanService;
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Diskon UM dari memo direksi (19 Des 2026): promo boleh tanpa tanggal selesai,
 * dua promo boleh berjalan bersamaan asal unitnya tidak sama, dan satu SPR boleh
 * membawa potongan booking fee sekaligus potongan UM (mis. MENYALA + Unit Ready).
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->sales = Sales::create([
        'kode' => 'SLS-G', 'nama' => 'Sales Ganda', 'is_aktif' => true,
        'dbos_username' => 'sales-ganda', 'dbos_password' => 'rahasia123',
    ]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole('admin-sales');

    $this->svc = app(PromoPenjualanService::class);
});

function unitGanda(string $blok, string $nomor = '1'): Rumah
{
    return Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'available',
    ]);
}

/** SPR KPR: UTJ 1 juta, UM 10 juta, satu termin cicilan 9 juta — seperti SPR AC-04. */
function sprGanda(Rumah $rumah, string $tanggal = '2026-11-15', array $isi = []): Spr
{
    $prospect = ProspectCustomer::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'nama_lengkap' => 'KONSUMEN '.$rumah->blok,
        'nik' => '33'.str_pad((string) crc32($rumah->blok.$rumah->nomor_unit), 14, '0'),
        'hp' => '628100000001', 'sumber' => 'Walk-in', 'status' => 'finish', 'tanggal_lahir' => '2002-07-27',
    ]);
    $booking = Booking::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'tanggal_booking' => $tanggal, 'tanggal_expired' => $tanggal, 'status' => 'sukses',
    ]);
    $spr = Spr::create($isi + [
        'booking_id' => $booking->id, 'sales_id' => test()->sales->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'kategori' => 'subsidi', 'nomor_spr' => 'SPR/GANDA/'.$rumah->id, 'tanggal_spr' => $tanggal,
        'utj_tanggal_transaksi' => $tanggal,
        'harga_jual' => 185_000_000, 'total_harga' => 193_000_000,
        'um_net' => 10_000_000, 'utj_nominal' => 1_000_000, 'nilai_kpr' => 179_000_000,
        'jenis_pembayaran' => 'kpr', 'status' => 'approved',
    ]);
    $spr->terminPembayaran()->create(['jenis' => 'bf', 'urutan' => 0, 'jumlah_jadwal' => 1_000_000]);
    $spr->terminPembayaran()->create(['jenis' => 'um', 'urutan' => 1, 'jumlah_jadwal' => 9_000_000]);

    return $spr->fresh();
}

function promoGanda(array $isi, array $rumahIds = []): PromoPenjualan
{
    return test()->svc->simpan($isi + [
        'proyek_id' => test()->proyek->id, 'semua_unit' => $rumahIds === [],
    ], $rumahIds, [], test()->admin->id);
}

/** Booking fee 110 ribu, 13–15 Nov, semua unit — seperti MENYALA. */
function promoMenyala(): PromoPenjualan
{
    return promoGanda(['nama' => 'MENYALA', 'jenis' => 'booking_fee_tetap', 'booking_fee_tetap' => 110_000,
        'berlaku_mulai' => '2026-11-13', 'berlaku_sampai' => '2026-11-15']);
}

function terminUm(Spr $spr): float
{
    return (float) $spr->terminPembayaran()->where('jenis', 'um')->sum('jumlah_jadwal');
}

// ─────────────── Masa berlaku tanpa tanggal selesai ───────────────

it('menyimpan promo tanpa tanggal selesai dan memberlakukannya seterusnya', function () {
    $promo = promoGanda(['nama' => 'Unit Ready Akad Januari - 7.5 jt', 'jenis' => 'um', 'potongan_um' => 7_500_000,
        'berlaku_mulai' => '2026-12-17', 'berlaku_sampai' => '']);

    expect($promo->berlaku_sampai)->toBeNull()
        ->and($promo->labelMasa())->toBe('17 Des 2026 – sampai dinonaktifkan')
        ->and($promo->sudahLewat())->toBeFalse()
        ->and(PromoPenjualan::berlakuPada('2028-06-01')->whereKey($promo->id)->exists())->toBeTrue()
        ->and(PromoPenjualan::berlakuPada('2026-12-16')->whereKey($promo->id)->exists())->toBeFalse()
        ->and($this->svc->untukSales(Carbon::parse('2027-03-01'))['berjalan']->pluck('id'))->toContain($promo->id);

    $promo->update(['is_aktif' => false]);

    expect(PromoPenjualan::berlakuPada('2028-06-01')->whereKey($promo->id)->exists())->toBeFalse();
});

// ─────────────── Beririsan dihitung per unit ───────────────

it('membolehkan dua promo berjalan bersamaan kalau unitnya berbeda', function () {
    $a = unitGanda('GA');
    $b = unitGanda('GB');

    promoGanda(['nama' => 'Unit Ready Akad Desember - 5 jt', 'jenis' => 'um', 'potongan_um' => 5_000_000,
        'berlaku_mulai' => '2026-11-27', 'berlaku_sampai' => null], [$a->id]);
    $januari = promoGanda(['nama' => 'Unit Ready Akad Januari - 7.5 jt', 'jenis' => 'um', 'potongan_um' => 7_500_000,
        'berlaku_mulai' => '2026-12-17', 'berlaku_sampai' => null], [$b->id]);

    expect($januari->exists)->toBeTrue();
});

it('menolak dua promo bersamaan di unit yang sama, juga bila salah satunya untuk semua unit', function () {
    $a = unitGanda('GC');
    promoGanda(['nama' => 'Desember', 'jenis' => 'um', 'potongan_um' => 5_000_000,
        'berlaku_mulai' => '2026-11-27', 'berlaku_sampai' => null], [$a->id]);

    expect(fn () => promoGanda(['nama' => 'Januari', 'jenis' => 'um', 'potongan_um' => 7_500_000,
        'berlaku_mulai' => '2026-12-17', 'berlaku_sampai' => null], [$a->id]))->toThrow(ValidationException::class)
        ->and(fn () => promoGanda(['nama' => 'Flash Sale', 'jenis' => 'booking_fee_tetap', 'booking_fee_tetap' => 110_000,
            'berlaku_mulai' => '2027-01-10', 'berlaku_sampai' => '2027-01-12']))->toThrow(ValidationException::class);
});

// ─────────────── Dua promo dalam satu SPR ───────────────

it('menambahkan diskon UM di atas promo booking fee dan menjumlah potongannya', function () {
    $unit = unitGanda('GD');
    $menyala = promoMenyala();
    $spr = sprGanda($unit);
    $this->svc->lampirkan($spr, $menyala, 'promo awal', $this->admin->id);
    $desember = promoGanda(['nama' => 'Unit Ready Akad Desember - 5 jt', 'jenis' => 'um', 'potongan_um' => 5_000_000,
        'berlaku_mulai' => '2026-11-27', 'berlaku_sampai' => null], [$unit->id]);

    // UTJ 15 Nov sebelum memo 27 Nov — dipasang khusus atas keputusan direksi.
    $spr = $this->svc->lampirkan($spr->fresh(), $desember, 'Memo direksi 27 Nov: pindah Non Lot ke unit ready', $this->admin->id, abaikanMasa: true);

    expect($spr->daftarPromo->pluck('promo_penjualan_id')->all())->toBe([$menyala->id, $desember->id])
        ->and($spr->promo_penjualan_id)->toBe($menyala->id)
        ->and((float) $spr->promo_potongan_utj)->toBe(890_000.0)
        ->and((float) $spr->promo_potongan_um)->toBe(5_000_000.0)
        ->and($spr->umKonsumen())->toBe(4_110_000.0)
        ->and($spr->utjKonsumen())->toBe(110_000.0)
        ->and($spr->namaPromo())->toBe('MENYALA + Unit Ready Akad Desember - 5 jt')
        ->and(terminUm($spr))->toBe(4_000_000.0);
});

it('menolak promo kedua di luar masa berlakunya lewat jalur biasa', function () {
    $unit = unitGanda('GE');
    $spr = sprGanda($unit);
    $desember = promoGanda(['nama' => 'Desember', 'jenis' => 'um', 'potongan_um' => 5_000_000,
        'berlaku_mulai' => '2026-11-27', 'berlaku_sampai' => null], [$unit->id]);

    expect(fn () => $this->svc->lampirkan($spr, $desember, 'coba', $this->admin->id))->toThrow(ValidationException::class);
});

it('menolak dua potongan booking fee pada satu SPR', function () {
    $unit = unitGanda('GF');
    $spr = sprGanda($unit);
    $this->svc->lampirkan($spr, promoMenyala(), 'awal', $this->admin->id);
    $kapur = promoGanda(['nama' => 'KAPUR', 'jenis' => 'booking_fee_tetap', 'booking_fee_tetap' => 110_000,
        'berlaku_mulai' => '2026-11-25', 'berlaku_sampai' => '2026-11-29']);

    expect(fn () => $this->svc->lampirkan($spr->fresh(), $kapur, 'kedua', $this->admin->id, abaikanMasa: true))
        ->toThrow(ValidationException::class);
});

it('melepas satu promo tanpa menyentuh promo lainnya', function () {
    $unit = unitGanda('GG');
    $menyala = promoMenyala();
    $spr = sprGanda($unit);
    $this->svc->lampirkan($spr, $menyala, 'awal', $this->admin->id);
    $desember = promoGanda(['nama' => 'Desember', 'jenis' => 'um', 'potongan_um' => 5_000_000,
        'berlaku_mulai' => '2026-11-27', 'berlaku_sampai' => null], [$unit->id]);
    $this->svc->lampirkan($spr->fresh(), $desember, 'memo', $this->admin->id, abaikanMasa: true);

    $spr = $this->svc->lepas($spr->fresh(), 'akad mundur, syarat tidak terpenuhi', $this->admin->id, $desember->id);

    expect($spr->daftarPromo->pluck('promo_penjualan_id')->all())->toBe([$menyala->id])
        ->and((float) $spr->promo_potongan_um)->toBe(0.0)
        ->and((float) $spr->promo_potongan_utj)->toBe(890_000.0)
        ->and($spr->umKonsumen())->toBe(9_110_000.0)
        ->and(terminUm($spr))->toBe(9_000_000.0);
});

it('mencatat promo SPR yang dibuat langsung berpromo di daftar promonya', function () {
    $unit = unitGanda('GH');
    $menyala = promoMenyala();
    $spr = sprGanda($unit, '2026-11-14', [
        'promo_penjualan_id' => $menyala->id, 'promo_potongan_utj' => 890_000, 'promo_at' => now(),
    ]);

    expect(SprPromo::where('spr_id', $spr->id)->pluck('promo_penjualan_id')->all())->toBe([$menyala->id])
        ->and((float) SprPromo::where('spr_id', $spr->id)->value('potongan_utj'))->toBe(890_000.0);
});

it('menjumlah potongan per promo dari daftar promonya, bukan dari ringkasan SPR', function () {
    $unit = unitGanda('GI');
    $menyala = promoMenyala();
    $spr = sprGanda($unit);
    $this->svc->lampirkan($spr, $menyala, 'awal', $this->admin->id);
    $desember = promoGanda(['nama' => 'Desember', 'jenis' => 'um', 'potongan_um' => 5_000_000,
        'berlaku_mulai' => '2026-11-27', 'berlaku_sampai' => null], [$unit->id]);
    $this->svc->lampirkan($spr->fresh(), $desember, 'memo', $this->admin->id, abaikanMasa: true);

    $menyala = PromoPenjualan::withSum('pemakaian as total_utj', 'potongan_utj')
        ->withSum('pemakaian as total_um', 'potongan_um')->find($menyala->id);

    expect((float) $menyala->total_utj)->toBe(890_000.0)
        ->and((float) $menyala->total_um)->toBe(0.0)
        ->and($desember->spr()->first()->pivot->potongan_um)->toEqual('5000000.00');
});

// ─────────────── Tampilan ───────────────

it('menampilkan dan menyaring dua promo di Laporan Matrix', function () {
    $unit = unitGanda('GJ');
    $menyala = promoMenyala();
    $spr = sprGanda($unit);
    $this->svc->lampirkan($spr, $menyala, 'awal', $this->admin->id);
    $desember = promoGanda(['nama' => 'Unit Ready Akad Desember - 5 jt', 'jenis' => 'um', 'potongan_um' => 5_000_000,
        'berlaku_mulai' => '2026-11-27', 'berlaku_sampai' => null], [$unit->id]);
    $this->svc->lampirkan($spr->fresh(), $desember, 'memo', $this->admin->id, abaikanMasa: true);

    $baris = app(MatrixSistemService::class)->unit($this->proyek->id)->firstWhere('blok', 'GJ');

    expect($baris->promo)->toBe('MENYALA + Unit Ready Akad Desember - 5 jt')
        ->and(MatrixUnit::pecahPromo($baris->promo))->toBe(['MENYALA', 'Unit Ready Akad Desember - 5 jt'])
        ->and((float) $baris->total_um)->toBe(4_110_000.0);

    $direktur = User::factory()->create();
    $direktur->assignRole('direktur');
    session([ProyekAktif::SESI => $this->proyek->id]);

    Livewire::actingAs($direktur)->test('pages::matrix.sistem')
        ->set('tab', 'non-lot')->set('progMin', '')->set('progMax', '')
        ->set('promo', 'Unit Ready Akad Desember - 5 jt')
        ->assertSee('KONSUMEN GJ');
});

it('menawarkan promo lain dan melepas per promo dari detail SPR Admin Sales', function () {
    $unit = unitGanda('GK');
    $menyala = promoMenyala();
    $spr = sprGanda($unit, '2026-12-18');
    $januari = promoGanda(['nama' => 'Unit Ready Akad Januari - 7.5 jt', 'jenis' => 'um', 'potongan_um' => 7_500_000,
        'berlaku_mulai' => '2026-12-17', 'berlaku_sampai' => null], [$unit->id]);

    Livewire::actingAs($this->admin)->test('pages::marketing.spr-show', ['id' => $spr->id])
        ->call('setTab', 'rincian')
        ->assertSee('Lampirkan promo yang terlewat')
        ->call('bukaPromo')
        ->set('promoPilihId', $januari->id)
        ->set('promoAlasan', 'Memo direksi 17 Des')
        ->call('lampirkanPromo')
        ->assertHasNoErrors()
        ->assertSee('Unit Ready Akad Januari - 7.5 jt')
        ->call('bukaLepasPromo', $januari->id)
        ->set('promoAlasan', 'akad mundur ke Februari')
        ->call('lepasPromo');

    expect($spr->fresh()->promo_penjualan_id)->toBeNull()
        ->and(terminUm($spr))->toBe(9_000_000.0);
});
