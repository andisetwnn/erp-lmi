<?php

use App\Models\Master\Bank;
use App\Models\User;
use App\Support\ModeLihat;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Peran Advisor (28 Des 2026): melihat hampir semua seperti admin, tanpa User Akses dan
 * Notifikasi, dan tidak bisa menambah, mengubah, menghapus, atau mengunggah apa pun.
 */
beforeEach(function () {
    $this->seed();

    $this->advisor = User::factory()->create(['username' => 'advisor.uji', 'password' => Hash::make('SandiAdvisor123')]);
    $this->advisor->assignRole('advisor');
    $this->admin = User::where('username', 'admin')->sole();
});

it('mengarahkan Advisor ke Dashboard Direksi', function () {
    $this->actingAs($this->advisor)->get(route('dashboard'))->assertRedirect(route('dashboard.direksi'));
    $this->get(route('dashboard.direksi'))->assertOk();
});

it('membuka halaman daftar yang biasanya khusus pengelola', function (string $rute) {
    $this->actingAs($this->advisor)->get(route($rute))->assertOk();
})->with([
    'master.customer.index', 'master.prospect-customer.index', 'master.rumah.index', 'master.tipe-rumah.index',
    'master.proyek.index', 'master.sales.index', 'master.coa.index', 'master.supplier.index', 'master.subcon.index',
    'marketing.promo.index', 'marketing.target.index', 'finance.penerimaan-konsumen.index', 'finance.tempel-materai.index',
    'akunting.jurnal-umum.index', 'marketing.spr.index', 'monitoring.index', 'laporan.index',
]);

it('tidak membuka User Akses, Notifikasi, dan halaman input', function (string $rute, array $param) {
    $this->actingAs($this->advisor)->get(route($rute, $param))->assertForbidden();
})->with([
    'user akses' => ['user-akses.index', []],
    'pengaturan notifikasi' => ['user-akses.notifikasi', []],
    'input jurnal' => ['akunting.input-jurnal.index', []],
    'registrasi subkon' => ['master.subcon.create', []],
    'editor peta siteplan' => ['master.proyek.siteplan-mapping', ['id' => 1]],
    'PR baru' => ['pembelian.permintaan.create', []],
]);

it('menolak setiap penyimpanan data walau tombolnya terlewat disembunyikan', function () {
    $jumlah = Bank::count();

    Livewire::actingAs($this->advisor)
        ->test('pages::master.bank')
        ->call('create')
        ->set('nama', 'Bank Coba Advisor')
        ->call('save')
        ->assertForbidden();

    expect(Bank::count())->toBe($jumlah);

    $this->actingAs($this->advisor);
    expect(fn () => Bank::first()->update(['nama' => 'Diubah Advisor']))->toThrow(AuthorizationException::class)
        ->and(fn () => Bank::first()->delete())->toThrow(AuthorizationException::class);
});

it('menolak unggahan berkas sebelum berkasnya masuk', function () {
    Livewire::actingAs($this->advisor)
        ->test('pages::master.customer')
        ->call('_startUpload', 'fotoKtp', [['name' => 'ktp.jpg', 'size' => 1000, 'type' => 'image/jpeg']], false)
        ->assertForbidden();
});

it('tetap bisa masuk, keluar, dan tercatat di Monitoring', function () {
    $this->post(route('login.store'), ['username' => 'advisor.uji', 'password' => 'SandiAdvisor123', 'remember' => 'on'])->assertRedirect();
    $this->assertAuthenticatedAs($this->advisor);
    expect(Activity::where('event', 'login.berhasil')->where('causer_id', $this->advisor->id)->exists())->toBeTrue();

    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();
});

it('menyembunyikan tombol aksi dan menu User Akses, tapi menampilkan Master Data dan Jurnal Umum', function () {
    $halaman = $this->actingAs($this->advisor)->get(route('master.bank.index'))->assertOk()->getContent();

    expect($halaman)->toContain('[wire\:click="create"]')
        ->toContain(route('master.customer.index'))
        ->toContain(route('akunting.jurnal-umum.index'))
        ->not->toContain(route('user-akses.index'));
});

it('tidak mengubah apa pun untuk Super Admin', function () {
    expect(ModeLihat::aktif($this->admin))->toBeFalse();

    $halaman = $this->actingAs($this->admin)->get(route('master.bank.index'))->assertOk()->getContent();
    expect($halaman)->not->toContain('[wire\:click="create"]');

    Livewire::actingAs($this->admin)
        ->test('pages::master.bank')
        ->call('create')
        ->set('nama', 'Bank Baru Admin')
        ->call('save')
        ->assertHasNoErrors();

    expect(Bank::where('nama', 'Bank Baru Admin')->exists())->toBeTrue();
});

it('menampilkan peran direktur sebagai Direksi dan mengunci nama peran bawaan', function () {
    Livewire::actingAs($this->admin)
        ->test('pages::master.user')
        ->set('renameOldName', 'direktur')
        ->set('renameNewName', 'direksi')
        ->call('renameRole');

    expect(Role::where('name', 'direktur')->exists())->toBeTrue()
        ->and(Role::where('name', 'direksi')->exists())->toBeFalse();

    $this->actingAs($this->admin)->get(route('user-akses.index'))->assertOk()->assertSee('Direksi');
});
