<?php

use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\TempatKerja;
use App\Models\Master\TipeRumah;
use App\Models\User;
use App\Support\BusinessActivityLogger;
use Database\Seeders\PerusahaanAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/**
 * Perbaikan audit keamanan 23 Des 2026, Tahap 1 dan sebagian Tahap 2 (27 Des 2026):
 * seeder (K1/S6), halaman tanda tangan konsumen (T2), batas percobaan login (T3),
 * catatan login di Monitoring (R2), header pengaman (S5), syarat sandi (S1), dan
 * akun nonaktif yang langsung keluar (S2).
 */
beforeEach(function () {
    $this->seed();
    $this->admin = User::where('username', 'admin')->sole();
});

/** SPR yang siap ditandatangani konsumen lewat link `token-uji`; NIK konsumen 3201000000007777. */
function sprSiapTtdKeamanan(): Spr
{
    $proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $proyek->id)->first();
    $sales = Sales::create([
        'kode' => 'SLS-KA', 'nama' => 'Sales Keamanan', 'telepon' => '081200000077', 'is_aktif' => true,
        'dbos_username' => 'sales-ka', 'dbos_password' => 'RahasiaSales123',
    ]);
    $rumah = Rumah::create([
        'proyek_id' => $proyek->id, 'tipe_rumah_id' => $tipe->id,
        'blok' => 'KA', 'nomor_unit' => '1', 'status' => 'available',
    ]);
    $kantor = TempatKerja::create(['nama' => 'PT Uji Keamanan', 'alamat' => 'Jl. Sudirman No. 7']);
    $prospect = ProspectCustomer::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id,
        'nama_lengkap' => 'RINA AMANAH', 'hp' => '628120000077', 'sumber' => 'Walk-in', 'status' => 'finish',
        'nik' => '3201000000007777', 'npwp' => '12.345.678.9-012.000', 'tempat_kerja_id' => $kantor->id,
        'alamat' => 'Jl. Contoh No. 7', 'bi_kol' => '1', 'bi_dbr' => 30,
    ]);
    foreach ([1, 2] as $i) {
        $prospect->kontakDarurat()->create(['nama' => "Kontak $i", 'hubungan' => 'saudara', 'nomor_telepon' => '62813000007'.$i]);
    }
    $booking = Booking::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    return Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $sales->id, 'prospect_customer_id' => $prospect->id,
        'rumah_id' => $rumah->id, 'kategori' => $tipe->kategori, 'nomor_spr' => 'SPR/2026/12/00977',
        'tanggal_spr' => now(), 'harga_jual' => 198_000_000, 'total_harga' => 198_000_000,
        'um_net' => 15_000_000, 'utj_nominal' => 0, 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
        'pm_approved_at' => now(),
        'konsumen_signing_link_hash' => 'token-uji', 'konsumen_signing_link_expires_at' => now()->addDay(),
    ]);
}

// ── K1/S6: seeder ──

it('tidak menimpa sandi admin dan tidak menyimpan hash sandi saat seeder dijalankan ulang', function () {
    $this->admin->update(['password' => Hash::make('SandiBaruAman123')]);

    $this->seed(PerusahaanAdminSeeder::class);

    expect(Hash::check('SandiBaruAman123', $this->admin->fresh()->password))->toBeTrue()
        ->and($this->admin->fresh()->hasRole('super-admin'))->toBeTrue()
        ->and(file_get_contents(database_path('seeders/PerusahaanAdminSeeder.php')))->not->toContain('$2y$');
});

// ── T2: halaman tanda tangan konsumen ──

it('menolak perubahan token, status, dan hasil verifikasi NIK dari browser', function (string $properti, mixed $nilai) {
    sprSiapTtdKeamanan();

    expect(fn () => Livewire::test('pages::public.spr-sign', ['token' => 'token-uji'])->set($properti, $nilai))
        ->toThrow(CannotUpdateLockedPropertyException::class);
})->with([
    'hasil verifikasi' => ['nikVerified', true],
    'status link' => ['status', 'ready'],
    'token' => ['token', 'token-lain'],
]);

it('mengunci verifikasi NIK setelah 5 kali salah, lalu NIK benar pun ditahan', function () {
    $spr = sprSiapTtdKeamanan();
    $halaman = Livewire::test('pages::public.spr-sign', ['token' => 'token-uji']);

    foreach (range(1, 5) as $_) {
        $halaman->set('nikInput', '3201000000000000')->call('verifyNik')->assertHasErrors('nikInput');
    }

    $halaman->set('nikInput', '3201000000007777')->call('verifyNik')->assertSet('nikVerified', false);

    expect($halaman->errors()->first('nikInput'))->toContain('Terlalu banyak percobaan NIK')
        ->and($spr->fresh()->konsumen_signed_at)->toBeNull();
});

it('menerima NIK yang benar', function () {
    sprSiapTtdKeamanan();

    Livewire::test('pages::public.spr-sign', ['token' => 'token-uji'])
        ->set('nikInput', '3201000000007777')
        ->call('verifyNik')
        ->assertHasNoErrors()
        ->assertSet('nikVerified', true);

    expect(session('spr-sign-nik-ok:token-uji'))->toBeTrue();
});

// ── T3 + R2: login DBOS ──

it('tidak menyebut akun DBOS nonaktif sebelum sandinya benar', function () {
    Sales::create([
        'kode' => 'SLS-NA', 'nama' => 'Sales Nonaktif', 'is_aktif' => false,
        'dbos_username' => 'sales-na', 'dbos_password' => 'RahasiaSales123',
    ]);

    $salah = Livewire::test('pages::dbos.login')->set('dbos_username', 'sales-na')->set('password', 'tebakan')->call('login');
    $benar = Livewire::test('pages::dbos.login')->set('dbos_username', 'sales-na')->set('password', 'RahasiaSales123')->call('login');

    expect($salah->errors()->first('dbos_username'))->toBe('Username atau password salah.')
        ->and($benar->errors()->first('dbos_username'))->toBe('Akun sales ini sedang non-aktif. Hubungi admin.');
    $this->assertGuest('sales');
});

it('membatasi percobaan login DBOS dan mencatatnya di Monitoring', function () {
    $sales = Sales::create([
        'kode' => 'SLS-LG', 'nama' => 'Sales Login', 'is_aktif' => true,
        'dbos_username' => 'sales-lg', 'dbos_password' => 'RahasiaSales123',
    ]);

    foreach (range(1, 5) as $_) {
        Livewire::test('pages::dbos.login')->set('dbos_username', 'sales-lg')->set('password', 'tebakan')->call('login');
    }
    $ditahan = Livewire::test('pages::dbos.login')->set('dbos_username', 'sales-lg')->set('password', 'RahasiaSales123')->call('login');

    expect($ditahan->errors()->first('dbos_username'))->toContain('Terlalu banyak percobaan masuk')
        ->and(Activity::where('event', 'login.gagal')->count())->toBe(5)
        ->and(Activity::where('event', 'login.dikunci')->count())->toBe(1)
        ->and(Activity::where('event', 'login.gagal')->first()->causer?->is($sales))->toBeTrue();
    $this->assertGuest('sales');
});

it('mencatat login DBOS yang berhasil', function () {
    $sales = Sales::create([
        'kode' => 'SLS-OK', 'nama' => 'Sales Berhasil', 'is_aktif' => true,
        'dbos_username' => 'sales-ok', 'dbos_password' => 'RahasiaSales123',
    ]);

    Livewire::test('pages::dbos.login')->set('dbos_username', 'sales-ok')->set('password', 'RahasiaSales123')->call('login')
        ->assertHasNoErrors();

    $log = Activity::where('event', 'login.berhasil')->sole();
    expect($log->causer?->is($sales))->toBeTrue()
        ->and($log->properties['aplikasi'])->toBe('DBOS');
});

// ── T3 + R2: login ERP ──

it('mencatat login ERP berhasil dan gagal tanpa pernah menyimpan sandi', function () {
    $staf = User::factory()->create(['username' => 'staf.uji', 'password' => Hash::make('SandiBenar12345')]);

    $this->post(route('login.store'), ['username' => 'staf.uji', 'password' => 'SandiSalah999'])
        ->assertSessionHasErrors(['username' => 'Username atau password salah.']);
    $this->post(route('login.store'), ['username' => 'tidak.ada', 'password' => 'SandiSalah999']);
    $this->post(route('login.store'), ['username' => 'staf.uji', 'password' => 'SandiBenar12345'])->assertRedirect();

    $gagal = Activity::where('event', 'login.gagal')->orderBy('id')->get();
    expect($gagal)->toHaveCount(2)
        ->and($gagal[0]->properties['akun_terdaftar'])->toBeTrue()
        ->and($gagal[0]->causer?->is($staf))->toBeTrue()
        ->and($gagal[1]->properties['akun_terdaftar'])->toBeFalse()
        ->and(Activity::where('event', 'login.berhasil')->sole()->causer?->is($staf))->toBeTrue()
        ->and(Activity::pluck('properties')->toJson())->not->toContain('SandiSalah999')->not->toContain('SandiBenar12345');
});

it('menampilkan pesan di form login ERP saat percobaan terlalu banyak, bukan halaman 429', function () {
    User::factory()->create(['username' => 'staf.kunci', 'password' => Hash::make('SandiBenar12345')]);

    foreach (range(1, 5) as $_) {
        $this->post(route('login.store'), ['username' => 'staf.kunci', 'password' => 'SandiSalah999']);
    }

    $this->from(route('login'))
        ->post(route('login.store'), ['username' => 'staf.kunci', 'password' => 'SandiBenar12345'])
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors('username');

    expect(session('errors')->first('username'))->toContain('Terlalu banyak percobaan masuk')
        ->and(Activity::where('event', 'login.dikunci')->count())->toBe(1);
    $this->assertGuest();
});

// ── R2: Monitoring ──

it('memisahkan login dari tampilan Semua di Monitoring, kecuali yang dikunci', function () {
    BusinessActivityLogger::loginBerhasil($this->admin, 'web');
    BusinessActivityLogger::loginDikunci('penebak.sandi', 'web');
    $this->actingAs($this->admin);

    $semua = Livewire::test('pages::monitoring.index')->html();
    $login = Livewire::test('pages::monitoring.index')->set('category', 'login')->html();

    expect($semua)->not->toContain('Masuk ERP · Super Admin LMI')
        ->toContain('penebak.sandi')
        ->and($login)->toContain('Masuk ERP · Super Admin LMI');
});

// ── S5: header pengaman ──

it('memasang header pengaman di setiap halaman', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('X-Powered-By');
});

// ── S1: syarat sandi akun buatan Admin ──

it('mewajibkan sandi minimal 12 karakter berisi huruf dan angka untuk akun ERP dan DBOS', function () {
    $this->actingAs($this->admin);

    Livewire::test('pages::master.user')
        ->call('openCreate')
        ->set('name', 'Rina Baru')->set('username', 'rina.baru')->set('email', 'rina.baru@lmi.test')
        ->set('password', 'pendek12')->set('selectedRole', 'admin-sales')
        ->call('save')
        ->assertHasErrors('password');

    Livewire::test('pages::master.sales')
        ->set('salesDbosPassword', 'rahasia123')
        ->call('saveSales')
        ->assertHasErrors('salesDbosPassword');

    expect(User::where('username', 'rina.baru')->exists())->toBeFalse();
});

// ── S2: akun nonaktif langsung keluar ──

it('mengeluarkan akun ERP dan DBOS yang dinonaktifkan pada permintaan berikutnya', function () {
    $staf = User::factory()->create();
    $staf->assignRole('finance');
    $this->actingAs($staf)->get(route('profile.edit'))->assertOk();

    $staf->update(['is_aktif' => false]);
    $this->get(route('profile.edit'))->assertRedirect(route('login'));
    $this->assertGuest();

    $sales = Sales::create([
        'kode' => 'SLS-OFF', 'nama' => 'Sales Keluar', 'is_aktif' => true,
        'dbos_username' => 'sales-off', 'dbos_password' => 'RahasiaSales123',
    ]);
    $this->actingAs($sales, 'sales')->get(route('dbos.sales-home'))->assertOk();

    $sales->update(['is_aktif' => false]);
    $this->get(route('dbos.sales-home'))->assertRedirect(route('dbos.login'));
    $this->assertGuest('sales');
});
