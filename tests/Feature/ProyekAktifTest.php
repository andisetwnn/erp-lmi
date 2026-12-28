<?php

use App\Models\Master\Proyek;
use App\Models\User;
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Proyek aktif — picker di sidebar adalah satu-satunya sumber.
 *
 * Halaman yang datanya milik satu proyek tidak boleh menampilkan apa pun sebelum
 * proyek dipilih. Sekarang baru satu proyek, jadi kebocoran ke "semua proyek"
 * tidak terlihat; begitu ada proyek kedua, angka gabungan itu menyesatkan.
 *
 * Pengecualian yang disengaja: Dashboard Direksi (ringkasan lintas proyek),
 * Akunting (pembukuan per perusahaan), dan Matrix (belum terhubung ke proyek).
 */
beforeEach(function () {
    $this->seed();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');

    $this->proyek = Proyek::first();
    session()->forget(ProyekAktif::SESI);
});

it('mengganti picker saat halaman dibuka lewat link yang membawa proyek', function () {
    expect(ProyekAktif::sinkron($this->proyek->id))->toBe($this->proyek->id)
        ->and(session(ProyekAktif::SESI))->toBe($this->proyek->id);
});

it('mengabaikan link yang membawa proyek yang tidak ada', function () {
    session([ProyekAktif::SESI => $this->proyek->id]);

    expect(ProyekAktif::sinkron(999999))->toBe($this->proyek->id);
});

it('memakai picker kalau link tidak membawa proyek', function () {
    expect(ProyekAktif::sinkron())->toBeNull();

    session([ProyekAktif::SESI => $this->proyek->id]);

    expect(ProyekAktif::sinkron())->toBe($this->proyek->id);
});

it('meminta proyek dipilih dulu di setiap halaman per proyek', function (string $halaman) {
    Livewire::actingAs($this->admin)
        ->test($halaman)
        ->assertSee('Pilih proyek');
})->with([
    'dashboard executive' => 'pages::dashboard.executive',
    'dashboard finance' => 'pages::dashboard.finance',
    'dashboard kpr' => 'pages::dashboard.kpr',
    'dashboard pm' => 'pages::dashboard.pm',
    'dashboard sales' => 'pages::dashboard.sales',
    'dashboard teknik' => 'pages::dashboard.teknik',
    'pindah kavling' => 'pages::marketing.spr-pindah-list',
    'target' => 'pages::marketing.target',
    'menu spr' => 'pages::marketing.spr',
    'rencana akad' => 'pages::pemberkasan.rencana-akad',
    'rencana akad per blok' => 'pages::pemberkasan.rencana-akad-blok',
    'approval rencana akad' => 'pages::pemberkasan.approval-rencana-akad',
    'customer' => 'pages::master.customer',
    'prospect customer' => 'pages::master.prospect-customer',
    'virtual account' => 'pages::master.virtual-account',
    'penerimaan konsumen' => 'pages::finance.penerimaan-konsumen',
    'e-materai' => 'pages::finance.tempel-materai',
    'input pemberkasan' => 'pages::pemberkasan.input',
    'data rumah teknik' => 'pages::teknik.rumah',
    'promo penjualan' => 'pages::marketing.promo-penjualan',
]);

it('tidak lagi menawarkan pilihan "Semua Proyek" di halaman per proyek', function (string $halaman) {
    session([ProyekAktif::SESI => $this->proyek->id]);

    Livewire::actingAs($this->admin)
        ->test($halaman)
        ->assertDontSee('Semua Proyek')
        ->assertDontSee('Semua proyek');
})->with([
    'customer' => 'pages::master.customer',
    'prospect customer' => 'pages::master.prospect-customer',
    'virtual account' => 'pages::master.virtual-account',
]);

it('mengikuti proyek yang dipilih di picker', function () {
    session([ProyekAktif::SESI => $this->proyek->id]);

    Livewire::actingAs($this->admin)
        ->test('pages::pemberkasan.rencana-akad')
        ->assertSet('proyekId', $this->proyek->id)
        ->assertDontSee('Pilih proyek dulu');
});

it('memuat ulang halaman yang sedang dibuka setelah proyek dipilih di picker', function () {
    session([ProyekAktif::SESI => 999]);

    // ?proyek= lama dibuang supaya tidak menimpa pilihan baru; filter lain tetap.
    // Di browser, request Livewire membawa Referer halaman ini; di tes dicadangkan lewat sesi.
    session()->setPreviousUrl(url('/finance/penerimaan-konsumen?proyek=999&search=rina'));

    Livewire::actingAs($this->admin)
        ->test('active-proyek')
        ->call('selectProyek', $this->proyek->id)
        ->assertRedirect(url('/finance/penerimaan-konsumen?search=rina'));

    expect(session(ProyekAktif::SESI))->toBe($this->proyek->id);
});

it('kembali ke dashboard kalau halaman asal bukan dari aplikasi ini', function () {
    session()->setPreviousUrl('https://contoh.example/halaman');

    Livewire::actingAs($this->admin)
        ->test('active-proyek')
        ->call('selectProyek', $this->proyek->id)
        ->assertRedirect(route('dashboard'));
});

it('mengabaikan pilihan proyek yang tidak ada', function () {
    session([ProyekAktif::SESI => $this->proyek->id]);

    Livewire::actingAs($this->admin)
        ->test('active-proyek')
        ->call('selectProyek', 999999)
        ->assertNoRedirect();

    expect(session(ProyekAktif::SESI))->toBe($this->proyek->id);
});

// ── Proyek terpilih otomatis & diingat, pemilih di bilah atas (28 Des 2026) ──

/** Proyek kedua, untuk kasus yang perlu memilih. */
function proyekKeduaUntukPemilih(): Proyek
{
    $kedua = Proyek::firstOrFail()->replicate();
    $kedua->fill(['nama_proyek' => 'Taman Kedua', 'nama_perumahan' => 'Perumahan Taman Kedua', 'kode_surat' => 'TK2'])->save();

    return $kedua;
}

it('langsung memakai satu-satunya proyek tanpa perlu memilih', function () {
    expect(Proyek::count())->toBe(1);

    $this->actingAs($this->admin)->followingRedirects()->get(route('dashboard'))->assertOk();

    expect(session(ProyekAktif::SESI))->toBe($this->proyek->id);
});

it('tidak memilih otomatis kalau proyek lebih dari satu dan belum pernah dipilih', function () {
    proyekKeduaUntukPemilih();

    $this->actingAs($this->admin)->followingRedirects()->get(route('dashboard'))
        ->assertOk()
        ->assertSee('Pilih Proyek');

    expect(session(ProyekAktif::SESI))->toBeNull();
});

it('mengingat proyek terakhir yang dipilih untuk login berikutnya', function () {
    $kedua = proyekKeduaUntukPemilih();
    session()->setPreviousUrl(url('/dashboard'));

    Livewire::actingAs($this->admin)->test('active-proyek')->call('selectProyek', $kedua->id);
    expect($this->admin->fresh()->proyek_terakhir_id)->toBe($kedua->id);

    // Sesi baru (login ulang): langsung memakai pilihan terakhir.
    session()->flush();
    $this->actingAs($this->admin->fresh())->followingRedirects()->get(route('dashboard'))->assertOk();

    expect(session(ProyekAktif::SESI))->toBe($kedua->id);
});

it('menampilkan proyek aktif di bilah atas, bukan di sidebar', function () {
    $halaman = $this->actingAs($this->admin)->followingRedirects()->get(route('dashboard'))->assertOk()->getContent();

    $awalSidebar = strpos($halaman, 'data-flux-sidebar');
    $akhirSidebar = strpos($halaman, '</ui-sidebar>');

    expect(substr_count($halaman, 'wire:name="active-proyek"'))->toBe(2)
        ->and(substr($halaman, $awalSidebar, max(0, $akhirSidebar - $awalSidebar)))->not->toContain('active-proyek')
        ->and($halaman)->toContain($this->proyek->nama_proyek);
});
