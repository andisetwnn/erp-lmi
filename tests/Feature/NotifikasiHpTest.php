<?php

use App\Models\Master\Booking;
use App\Models\Master\Perusahaan;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\TipeRumah;
use App\Models\NotifikasiAturan;
use App\Models\NotifikasiPerangkat;
use App\Models\User;
use App\Services\PengirimWebPush;
use App\Services\PushNotifikasiService;
use App\Support\BusinessActivityLogger;
use App\Support\Notifikasi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Notifikasi ke HP + Pengaturan Notifikasi (22 Des 2026): satu aturan per peran
 * untuk lonceng dan HP, saklar utama, jam tenang, daftar HP aktif.
 */
class PengirimPushPalsu extends PengirimWebPush
{
    /** @var list<array{endpoint: string, isi: array<string, mixed>}> */
    public array $terkirim = [];

    /** @var array<string, array{ok: bool, kedaluwarsa: bool, alasan: ?string}> */
    public array $jawaban = [];

    public function kirim(array $kunci, string $subjek, array $pesan): array
    {
        $hasil = [];
        foreach ($pesan as $p) {
            $this->terkirim[] = ['endpoint' => $p['endpoint'], 'isi' => json_decode($p['isi'], true)];
            $hasil[$p['endpoint']] = $this->jawaban[$p['endpoint']] ?? ['ok' => true, 'kedaluwarsa' => false, 'alasan' => null];
        }

        return $hasil;
    }
}

beforeEach(function () {
    $this->seed();
    Storage::fake('local');

    // Kejadian dari seeder (bila ada) dituntaskan dulu, lalu pengirim diganti tiruan.
    app(PushNotifikasiService::class)->kirimAntrian();
    app()->forgetInstance(PushNotifikasiService::class);
    $this->palsu = new PengirimPushPalsu;
    app()->instance(PengirimWebPush::class, $this->palsu);

    $this->direktur = User::factory()->create(['name' => 'Direktur Satu']);
    $this->direktur->assignRole('direktur');
    $this->pm = User::factory()->create(['name' => 'PM Satu']);
    $this->pm->assignRole('project-manager');
    $this->keuangan = User::factory()->create(['name' => 'Keuangan Satu']);
    $this->keuangan->assignRole('finance');
    $this->admin = User::factory()->create(['name' => 'Admin Satu']);
    $this->admin->assignRole('super-admin');
});

function hpNotif(User $user, string $nama): NotifikasiPerangkat
{
    $endpoint = 'https://fcm.googleapis.com/fcm/send/'.$nama;

    return NotifikasiPerangkat::create([
        'user_id' => $user->id, 'endpoint' => $endpoint, 'endpoint_hash' => NotifikasiPerangkat::hashDari($endpoint),
        'kunci_p256dh' => 'BKunciPublik'.$nama, 'kunci_auth' => 'auth'.$nama, 'perangkat' => 'Android · Chrome',
    ]);
}

function kejadianNotif(string $event, string $kalimat, ?User $oleh = null): Activity
{
    $log = activity(Notifikasi::kelompok($event))->event($event);
    if ($oleh) {
        $log->causedBy($oleh);
    }
    $log->log($kalimat);

    return Activity::latest('id')->first();
}

/** @return list<string> nama akhir endpoint yang dikirimi */
function hpTerkirim(PengirimPushPalsu $palsu): array
{
    return array_map(fn ($t) => basename($t['endpoint']), $palsu->terkirim);
}

it('mengisi aturan awal sama dengan lonceng sebelumnya', function () {
    $direktur = Notifikasi::kejadianUntuk($this->direktur);

    expect($direktur)->toContain('spr.submitted', 'spr.akad', 'utj.verified', 'realisasi.deleted', 'unit.updated')
        ->not->toContain('sertifikat.terbit', 'jurnal.dibuat', 'user.dibuat')
        ->and(Notifikasi::kejadianUntuk($this->keuangan))->toBe(['konsumen.signed', 'spr.submitted'])
        ->and(Notifikasi::kejadianUntuk($this->admin))->toEqualCanonicalizing($direktur);

    $kpr = User::factory()->create();
    $kpr->assignRole('admin-kpr');
    expect(Notifikasi::punyaLonceng($kpr))->toBeFalse();

    // Seeder yang dijalankan ulang tidak menimpa pilihan Super Admin.
    NotifikasiAturan::where('event', 'spr.akad')->delete();
    Notifikasi::isiAturanAwal();
    expect(NotifikasiAturan::where('event', 'spr.akad')->exists())->toBeFalse();
});

it('lonceng mengikuti pengaturan peran', function () {
    kejadianNotif('spr.akad', 'Akad unit AD-07 — BUDI');
    kejadianNotif('sertifikat.terbit', 'Sertifikat AD-07 terbit');

    Livewire::actingAs($this->direktur)->test('notification-bell')
        ->assertSee('Akad unit AD-07 — BUDI')
        ->assertDontSee('Sertifikat AD-07 terbit');

    $kpr = User::factory()->create();
    $kpr->assignRole('admin-kpr');
    NotifikasiAturan::create(['role_id' => Role::findByName('admin-kpr')->id, 'event' => 'sertifikat.terbit']);
    NotifikasiAturan::where('event', 'spr.akad')->where('role_id', Role::findByName('direktur')->id)->delete();

    expect(Notifikasi::punyaLonceng($kpr))->toBeTrue();
    Livewire::actingAs($kpr)->test('notification-bell')->assertSee('Sertifikat AD-07 terbit')->assertDontSee('Akad unit AD-07');
    Livewire::actingAs($this->direktur)->test('notification-bell')->assertDontSee('Akad unit AD-07 — BUDI');
});

it('mengirim kejadian ke HP penerimanya, tidak ke yang melakukannya', function () {
    hpNotif($this->direktur, 'hp-direktur');
    hpNotif($this->pm, 'hp-pm');
    hpNotif($this->keuangan, 'hp-keuangan');
    $kpr = User::factory()->create();
    $kpr->assignRole('admin-kpr');
    hpNotif($kpr, 'hp-kpr');

    kejadianNotif('spr.submitted', 'SPR #00321 diajukan — unit AD-07, BUDI', $this->direktur);
    app()->terminate();

    expect(hpTerkirim($this->palsu))->toEqualCanonicalizing(['hp-pm', 'hp-keuangan'])
        ->and($this->palsu->terkirim[0]['isi'])->toMatchArray([
            'judul' => 'SPR Diajukan',
            'isi' => 'SPR #00321 diajukan — unit AD-07, BUDI',
        ])
        ->and(NotifikasiPerangkat::where('perangkat', 'Android · Chrome')->whereNotNull('terakhir_terkirim_at')->count())->toBe(2);
});

it('menggabungkan beberapa kejadian dalam satu tindakan jadi satu notifikasi', function () {
    hpNotif($this->direktur, 'hp-direktur');

    kejadianNotif('utj.verified', 'UTJ unit AD-07 diverifikasi', $this->keuangan);
    kejadianNotif('realisasi.created', 'Realisasi UTJ Rp 1.000.000 unit AD-07', $this->keuangan);
    app()->terminate();

    expect($this->palsu->terkirim)->toHaveCount(1)
        ->and($this->palsu->terkirim[0]['isi']['judul'])->toBe('2 kejadian baru')
        ->and($this->palsu->terkirim[0]['isi']['isi'])->toBe("UTJ Diverifikasi — UTJ unit AD-07 diverifikasi\nRealisasi Pembayaran — Realisasi UTJ Rp 1.000.000 unit AD-07");
});

it('tidak mengirim ke HP saat notifikasi HP dimatikan atau jam tenang, lonceng tetap', function () {
    hpNotif($this->direktur, 'hp-direktur');
    $setelan = Perusahaan::firstOrFail();

    $setelan->update(['notif_hp_aktif' => false]);
    kejadianNotif('spr.akad', 'Akad unit AD-08');
    app()->terminate();
    expect($this->palsu->terkirim)->toBe([]);

    $setelan->update(['notif_hp_aktif' => true, 'notif_jam_tenang_mulai' => '21:00', 'notif_jam_tenang_selesai' => '07:00']);
    $this->travelTo(now()->setTime(23, 15));
    kejadianNotif('spr.akad', 'Akad unit AD-09');
    app()->terminate();
    expect($this->palsu->terkirim)->toBe([]);

    $this->travelTo(now()->setTime(10, 0));
    kejadianNotif('spr.akad', 'Akad unit AD-10');
    app()->terminate();
    expect(hpTerkirim($this->palsu))->toBe(['hp-direktur']);

    Livewire::actingAs($this->direktur)->test('notification-bell')->assertSee('Akad unit AD-08')->assertSee('Akad unit AD-09');
});

it('menghitung jam tenang yang melewati tengah malam', function () {
    $s = new Perusahaan(['notif_jam_tenang_mulai' => '21:00:00', 'notif_jam_tenang_selesai' => '07:00:00']);
    $siang = new Perusahaan(['notif_jam_tenang_mulai' => '12:00', 'notif_jam_tenang_selesai' => '13:00']);
    $jam = fn (string $j) => now()->setTimeFromTimeString($j);

    expect(Notifikasi::sedangJamTenang($s, $jam('21:00')))->toBeTrue()
        ->and(Notifikasi::sedangJamTenang($s, $jam('03:30')))->toBeTrue()
        ->and(Notifikasi::sedangJamTenang($s, $jam('07:00')))->toBeFalse()
        ->and(Notifikasi::sedangJamTenang($s, $jam('15:00')))->toBeFalse()
        ->and(Notifikasi::sedangJamTenang($siang, $jam('12:30')))->toBeTrue()
        ->and(Notifikasi::sedangJamTenang($siang, $jam('13:00')))->toBeFalse()
        ->and(Notifikasi::sedangJamTenang(new Perusahaan, $jam('12:30')))->toBeFalse();
});

it('menghapus langganan yang kedaluwarsa dan mencatat kiriman yang gagal', function () {
    $lama = hpNotif($this->direktur, 'hp-lama');
    $gagal = hpNotif($this->pm, 'hp-gagal');
    $this->palsu->jawaban = [
        $lama->endpoint => ['ok' => false, 'kedaluwarsa' => true, 'alasan' => '410 Gone'],
        $gagal->endpoint => ['ok' => false, 'kedaluwarsa' => false, 'alasan' => '500 Internal Server Error'],
    ];

    kejadianNotif('spr.akad', 'Akad unit AD-11');
    app()->terminate();

    expect(NotifikasiPerangkat::find($lama->id))->toBeNull()
        ->and($gagal->fresh()->galat)->toBe('500 Internal Server Error')
        ->and($gagal->fresh()->terakhir_gagal_at)->not->toBeNull();
});

it('mengaktifkan, menguji, dan mematikan notifikasi dari lonceng', function () {
    $langganan = ['endpoint' => 'https://fcm.googleapis.com/fcm/send/hp-baru', 'keys' => ['p256dh' => 'BKunci', 'auth' => 'rahasia']];

    Livewire::actingAs($this->direktur)
        ->test('notification-bell')
        ->call('aktifkanPerangkat', $langganan)
        ->call('cobaPerangkat', $langganan['endpoint']);

    $hp = NotifikasiPerangkat::sole();
    expect($hp->user_id)->toBe($this->direktur->id)
        ->and($hp->perangkat)->not->toBeNull()
        ->and(array_column(array_column($this->palsu->terkirim, 'isi'), 'judul'))->toBe(['Notifikasi percobaan', 'Notifikasi percobaan']);

    // HP yang sama dipakai orang lain → pindah ke akunnya, tidak dobel.
    Livewire::actingAs($this->pm)->test('notification-bell')->call('aktifkanPerangkat', $langganan);
    expect(NotifikasiPerangkat::sole()->user_id)->toBe($this->pm->id);

    Livewire::actingAs($this->pm)->test('notification-bell')->call('matikanPerangkat', $langganan['endpoint']);
    expect(NotifikasiPerangkat::count())->toBe(0);

    // Tanpa lonceng tidak bisa mendaftarkan HP.
    $teknik = User::factory()->create();
    $teknik->assignRole('admin-teknik');
    Livewire::actingAs($teknik)->test('notification-bell')->call('aktifkanPerangkat', $langganan)->assertForbidden();
});

it('melepas HP saat penggunanya keluar', function () {
    $hp = hpNotif($this->direktur, 'hp-bersama');

    $this->actingAs($this->direktur)
        ->withSession(['notifikasi_perangkat' => $hp->endpoint_hash])
        ->post(route('logout'));

    expect(NotifikasiPerangkat::count())->toBe(0);
});

it('membuat kunci VAPID sekali lalu memakainya terus', function () {
    $layanan = app(PushNotifikasiService::class);
    $kunci = $layanan->kunci();

    expect(strlen(rtrim($kunci['publicKey'], '=')))->toBe(87)
        ->and($layanan->kunci())->toBe($kunci)
        ->and(Storage::disk('local')->exists('notifikasi-vapid.json'))->toBeTrue();
});

it('mengenali perangkat dari user agent', function () {
    expect(Notifikasi::namaPerangkat('Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148'))->toBe('iPhone')
        ->and(Notifikasi::namaPerangkat('Mozilla/5.0 (Linux; Android 14; SM-A155F) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/25.0 Chrome/121.0 Mobile Safari/537.36'))->toBe('Android · Samsung Internet')
        ->and(Notifikasi::namaPerangkat('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36 Edg/131.0'))->toBe('Windows · Edge')
        ->and(Notifikasi::namaPerangkat(null))->toBeNull();
});

it('hanya Super Admin yang bisa membuka Pengaturan Notifikasi', function () {
    $this->actingAs($this->direktur)->get(route('user-akses.notifikasi'))->assertForbidden();
    $this->actingAs($this->admin)->get(route('user-akses.notifikasi'))
        ->assertOk()
        ->assertSee('Kejadian per peran')
        ->assertSee('Penerima notifikasi')
        ->assertSee('Belum aktif');
});

it('mengubah kejadian per peran dari halaman pengaturan dan mencatatnya', function () {
    $kprId = Role::findByName('admin-kpr')->id;

    $halaman = Livewire::actingAs($this->admin)->test('pages::master.notifikasi')
        ->set('peran', 'admin-kpr')
        ->assertSet('pilihan', [])
        ->set('pilihan', ['sertifikat.terbit', 'spr.akad', 'bukan.kejadian']);

    expect(NotifikasiAturan::where('role_id', $kprId)->orderBy('event')->pluck('event')->all())->toBe(['sertifikat.terbit', 'spr.akad'])
        ->and(Activity::where('event', 'notifikasi.diubah')->latest('id')->value('description'))
        ->toBe('Notifikasi Admin KPR: dinyalakan Akad Kredit, Sertifikat Terbit');

    $halaman->call('aturKelompok', 'legal', true);
    expect(NotifikasiAturan::where('role_id', $kprId)->where('event', 'like', 'sertifikat.%')->count())->toBe(5);

    $halaman->call('aturKelompok', 'legal', false);
    expect(NotifikasiAturan::where('role_id', $kprId)->pluck('event')->all())->toBe(['spr.akad']);
});

it('mengatur saklar utama, jam tenang, dan HP aktif dari halaman pengaturan', function () {
    $hp = hpNotif($this->direktur, 'hp-direktur');

    $halaman = Livewire::actingAs($this->admin)->test('pages::master.notifikasi')
        ->set('hpAktif', false)
        ->set('jamMulai', '22:00')
        ->set('jamSelesai', '22:00')
        ->set('jamTenang', true)
        ->assertHasErrors('jamSelesai')
        ->set('jamSelesai', '06:00')
        ->call('simpanJamTenang')
        ->assertHasNoErrors();

    $setelan = Perusahaan::firstOrFail();
    expect($setelan->notif_hp_aktif)->toBeFalse()
        ->and([substr($setelan->notif_jam_tenang_mulai, 0, 5), substr($setelan->notif_jam_tenang_selesai, 0, 5)])->toBe(['22:00', '06:00']);

    // Percobaan tetap terkirim walau notifikasi HP sedang dimatikan.
    $halaman->call('cobaPerangkat', $hp->id);
    expect(hpTerkirim($this->palsu))->toBe(['hp-direktur']);

    $halaman->assertSee('Android · Chrome')
        ->call('hapusPerangkat', $hp->id)
        ->assertDontSee('Android · Chrome');
    expect(NotifikasiPerangkat::count())->toBe(0);
});

// ── Permintaan persetujuan PM (28 Des 2026) ──

/** SPR yang UTJ-nya baru dikonfirmasi Keuangan — menunggu persetujuan PM. */
function sprMenungguPm(): Spr
{
    $proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $proyek->id)->first();
    $sales = Sales::create(['kode' => 'SLS-PM', 'nama' => 'Sales PM', 'is_aktif' => true, 'dbos_username' => 'sales-pm', 'dbos_password' => 'RahasiaSales123']);
    $rumah = Rumah::create(['proyek_id' => $proyek->id, 'tipe_rumah_id' => $tipe->id, 'blok' => 'AB', 'nomor_unit' => '4', 'status' => 'booking']);
    $prospek = ProspectCustomer::create(['sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'nama_lengkap' => 'MIFTAHUDIN', 'hp' => '628120004444', 'sumber' => 'Walk-in', 'status' => 'finish']);
    $booking = Booking::create(['sales_id' => $sales->id, 'proyek_id' => $proyek->id, 'prospect_customer_id' => $prospek->id, 'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses']);

    return Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $sales->id, 'prospect_customer_id' => $prospek->id, 'rumah_id' => $rumah->id,
        'kategori' => $tipe->kategori, 'nomor_spr' => 'SPR/2026/12/00888', 'tanggal_spr' => now(), 'harga_jual' => 198_000_000,
        'total_harga' => 198_000_000, 'um_net' => 15_000_000, 'utj_nominal' => 1_000_000, 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
    ]);
}

it('memberi tahu PM ada SPR yang menunggu persetujuannya dan membuka halaman Approval', function () {
    $spr = sprMenungguPm();
    hpNotif($this->pm, 'hp-pm');
    hpNotif($this->keuangan, 'hp-keuangan');

    // Keuangan mengonfirmasi UTJ: dua kejadian dalam satu tindakan.
    $this->actingAs($this->keuangan);
    BusinessActivityLogger::utjVerified($spr);
    BusinessActivityLogger::sprMenungguPm($spr);
    app()->terminate();

    $kePm = collect($this->palsu->terkirim)->firstWhere('endpoint', 'https://fcm.googleapis.com/fcm/send/hp-pm');

    expect(Notifikasi::kejadianUntuk($this->pm))->toContain('spr.menunggu_pm')
        ->and(hpTerkirim($this->palsu))->toBe(['hp-pm'])
        ->and($kePm['isi']['judul'])->toBe('SPR Menunggu Persetujuan PM')
        ->and($kePm['isi']['isi'])->toStartWith('SPR Menunggu Persetujuan PM — SPR #')
        ->and($kePm['isi']['url'])->toBe(route('approval.spr.show', $spr->id, absolute: false));
});

it('mencatat persetujuan dan pembatalan PM di Monitoring', function () {
    $spr = sprMenungguPm();

    Livewire::actingAs($this->pm)->test('pages::approval.spr-show', ['id' => $spr->id])->call('setujui');
    expect(Activity::where('event', 'spr.disetujui_pm')->sole()->causer?->is($this->pm))->toBeTrue();

    Livewire::actingAs($this->pm)->test('pages::approval.spr-show', ['id' => $spr->id])->call('batalkanApproval');
    expect(Activity::where('event', 'spr.batal_disetujui_pm')->exists())->toBeTrue()
        ->and(Notifikasi::katalog()['penjualan'] ?? [])->not->toHaveKey('spr.approved');
});
