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
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Dashboard Admin Legal (4 Des 2026): posisi dokumen legal unit dengan rumus yang
 * sama dengan kartu Data Sertifikat, plus dua daftar yang perlu ditindaklanjuti.
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->sales = Sales::create([
        'kode' => 'SLS-DL', 'nama' => 'Sales Legal', 'is_aktif' => true,
        'dbos_username' => 'sales-dl', 'dbos_password' => 'rahasia123',
    ]);

    $this->legal = User::factory()->create();
    $this->legal->assignRole('admin-legal');
    $this->actingAs($this->legal);
    session([ProyekAktif::SESI => $this->proyek->id]);
});

function unitDl(string $blok, string $nomor, array $legal = []): Rumah
{
    $rumah = Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'terjual',
    ]);

    if ($legal !== []) {
        Sertifikat::create($legal + ['rumah_id' => $rumah->id]);
    }

    return $rumah;
}

function akadDl(Rumah $rumah, string $nama, string $tglAkad): Spr
{
    $prospect = ProspectCustomer::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'nama_lengkap' => $nama, 'hp' => '628100004444', 'sumber' => 'Walk-in', 'status' => 'finish',
    ]);
    $booking = Booking::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    return Spr::create([
        'booking_id' => $booking->id, 'sales_id' => test()->sales->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/12/'.$rumah->id,
        'tanggal_spr' => now(), 'jenis_pembayaran' => 'kpr', 'status' => 'akad',
        'harga_jual' => 198_000_000, 'total_harga' => 198_000_000, 'um_net' => 15_000_000,
        'tgl_akad' => $tglAkad,
    ]);
}

it('mengarahkan Admin Legal ke dashboard-nya', function () {
    $this->get(route('dashboard'))->assertRedirect(route('dashboard.legal'));
    $this->get(route('dashboard.legal'))->assertOk()->assertSee('Kelengkapan Dokumen');
});

it('menghitung posisi unit sama persis dengan kartu Data Sertifikat', function () {
    akadDl(unitDl('LA', '1'), 'AKAD TANPA SERTIFIKAT', '2026-10-01');
    akadDl(unitDl('LA', '2', ['nib' => '0001', 'pbg_nomor' => 'PBG-1']), 'AKAD BELUM AJB', '2026-10-05');
    akadDl(unitDl('LA', '3', ['nib' => '0002', 'ajb_tanggal' => '2026-11-01']), 'AJB BELUM BALIK NAMA', '2026-10-09');
    unitDl('LA', '4', ['nib' => '0003', 'ajb_nomor' => 'AJB-4', 'balik_nama_tanggal' => '2026-11-20']);

    $dashboard = Livewire::test('pages::dashboard.legal')->viewData('tahap');
    $dataSertifikat = Livewire::withQueryParams(['proyek' => $this->proyek->id])
        ->test('pages::perizinan.data-sertifikat')->viewData('ringkasan');

    expect($dashboard)->toBe($dataSertifikat)
        ->and($dashboard['akad_belum_sertifikat'])->toBe(1)
        ->and($dashboard['akad_belum_ajb'])->toBe(2)
        ->and($dashboard['ajb_belum_balik_nama'])->toBe(1)
        ->and($dashboard['balik_nama'])->toBe(1);
});

it('mengurutkan unit akad tanpa sertifikat dari yang paling lama menunggu', function () {
    akadDl(unitDl('LB', '1'), 'AKAD BARU', '2026-11-20');
    akadDl(unitDl('LB', '2'), 'AKAD LAMA', '2026-09-01');
    akadDl(unitDl('LB', '3', ['nib' => '0009']), 'SUDAH SERTIFIKAT', '2026-08-01');

    $daftar = Livewire::test('pages::dashboard.legal')->viewData('akadBelumSertifikat');

    expect($daftar->map(fn (Rumah $r) => $r->sprAktif->prospectCustomer->nama_lengkap)->all())
        ->toBe(['AKAD LAMA', 'AKAD BARU']);
});

it('membuka Data Sertifikat sudah tersaring dari kartu dashboard', function () {
    akadDl(unitDl('LC', '1'), 'BELUM SERTIFIKAT', '2026-10-01');
    akadDl(unitDl('LC', '2', ['nib' => '0010']), 'SUDAH SERTIFIKAT', '2026-10-01');

    Livewire::test('pages::dashboard.legal')
        ->assertSee(route('perizinan.sertifikat.index', ['tahap' => 'akad_belum_sertifikat']), false);

    $unit = Livewire::withQueryParams(['proyek' => $this->proyek->id, 'tahap' => 'akad_belum_sertifikat'])
        ->test('pages::perizinan.data-sertifikat')->viewData('units');

    expect(collect($unit->items())->map->kode_unit->all())->toBe(['LC-01']);
});

it('tidak menampilkan harga maupun uang muka', function () {
    akadDl(unitDl('LD', '1'), 'KONSUMEN LEGAL', '2026-10-01');

    $html = Livewire::test('pages::dashboard.legal')->html();

    expect($html)->toContain('KONSUMEN LEGAL')
        ->and($html)->not->toContain('198.000.000')
        ->and($html)->not->toContain('15.000.000');
});
