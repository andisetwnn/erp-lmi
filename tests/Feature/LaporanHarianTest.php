<?php

use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\TargetMarketing;
use App\Models\Master\TipeRumah;
use App\Services\GambarLaporanHarian;
use App\Services\LaporanHarianService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * Laporan harian Telegram: angka Persediaan Rumah dan target vs realisasi
 * penjualan & akad sama dengan Dashboard Direksi, untuk data sampai akhir
 * tanggal laporan (bawaan kemarin), dikirim tiap pagi.
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->sales = Sales::create([
        'kode' => 'SLS-LH', 'nama' => 'Sales Laporan', 'is_aktif' => true,
        'dbos_username' => 'sales-lh', 'dbos_password' => 'rahasia123',
    ]);

    config([
        'services.telegram.token' => '123:ABC',
        'services.telegram.laporan_chat_id' => '-100777',
    ]);
});

function sprLh(string $blok, string $nomor, string $status, string $tanggalSpr, ?string $tglAkad = null): Spr
{
    $rumah = Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'terjual', 'lot' => 1,
    ]);
    $prospect = ProspectCustomer::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'nama_lengkap' => "KONSUMEN $blok$nomor", 'hp' => '628100004444', 'sumber' => 'Walk-in', 'status' => 'finish',
    ]);
    $booking = Booking::create([
        'sales_id' => test()->sales->id, 'proyek_id' => test()->proyek->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'tanggal_booking' => $tanggalSpr, 'tanggal_expired' => $tanggalSpr, 'status' => 'sukses',
    ]);

    return Spr::create([
        'booking_id' => $booking->id, 'sales_id' => test()->sales->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'kategori' => 'subsidi', 'nomor_spr' => "SPR/LH/$blok$nomor",
        'tanggal_spr' => $tanggalSpr, 'tgl_akad' => $tglAkad, 'jenis_pembayaran' => 'kpr', 'status' => $status,
        'harga_jual' => 198_000_000, 'total_harga' => 198_000_000, 'um_net' => 15_000_000,
    ]);
}

function laporanLh(string $tanggal): string
{
    return implode("\n", app(LaporanHarianService::class)->susun(CarbonImmutable::parse($tanggal)));
}

it('menghitung penjualan dan akad kemarin serta target vs realisasi setahun', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 07:00'));

    TargetMarketing::create(['proyek_id' => $this->proyek->id, 'tahun' => 2026, 'bulan' => 11, 'target_penjualan' => 10, 'target_akad' => 5]);
    TargetMarketing::create(['proyek_id' => $this->proyek->id, 'tahun' => 2026, 'bulan' => 12, 'target_penjualan' => 10, 'target_akad' => 8]);

    sprLh('LA', '1', 'approved', '2026-11-10');
    sprLh('LA', '2', 'approved', '2026-11-29');
    sprLh('LA', '3', 'cancelled', '2026-11-29');
    sprLh('LA', '4', 'akad', '2026-10-01', '2026-11-29');
    // Sesudah tanggal laporan — belum boleh terhitung.
    sprLh('LA', '5', 'akad', '2026-10-02', '2026-11-30');

    $teks = laporanLh('2026-11-29');

    expect($teks)
        ->toContain('Laporan Harian</b> · Minggu, 29 Nov 2026')
        ->toContain('<b>KEMARIN</b>   Penjualan <b>1</b> · Akad <b>1</b>')
        // Penjualan: Okt LA-04 & LA-05, Nov LA-01 & LA-02 (yang batal tidak dihitung) — dibanding target setahun.
        ->toContain('PENJUALAN 2026</b> · 4/20 (20%) · −16')
        ->toContain('Okt       0     2    +2')
        ->toContain('Nov      10     2    −8')
        ->toContain('Des      10     0   −10')
        // Akad sampai 29 Nov: hanya LA-04; bulan sebelum Nov tidak berisi angka sehingga dilewati.
        ->toContain('AKAD 2026</b> · 1/13 (8%) · −12')
        ->toContain('Nov       5     1    −4')
        ->toContain('Des       8     0    −8');
});

it('menampilkan persediaan rumah seperti di dashboard direksi', function () {
    sprLh('LB', '1', 'akad', '2026-09-01', '2026-10-15');
    sprLh('LB', '2', 'approved', '2026-11-01');

    $teks = laporanLh('2026-11-29');

    expect($teks)
        ->toContain('PERSEDIAAN RUMAH')
        ->toMatch('/Akad\s+1\s+\(\d+%\)/')
        ->toMatch('/Konsumen aktif\s+1/')
        ->toMatch('/Dibangun, blm akad\s+\d+\s+1 terjual · \d+ blm/');
});

it('hanya menampilkan teks dan menyimpan gambar tanpa mengirim saat --lihat', function () {
    Http::fake();
    sprLh('LG', '1', 'approved', '2026-11-29');
    $berkas = storage_path('app/laporan-harian/2026-11-29-'.Str::slug($this->proyek->nama_proyek).'.png');
    @unlink($berkas);

    $this->artisan('laporan:harian', ['--tanggal' => '2026-11-29', '--lihat' => true])
        ->expectsOutputToContain('Laporan Harian</b> · Minggu, 29 Nov 2026')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(is_file($berkas))->toBeTrue();
    @unlink($berkas);
});

it('mengirim teks lalu gambar laporan kemarin ke grup Telegram', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
    sprLh('LC', '1', 'approved', CarbonImmutable::yesterday()->toDateString());

    $this->artisan('laporan:harian')->assertSuccessful();

    $kiriman = Http::recorded()->map(fn ($pasangan) => $pasangan[0]);
    $bagian = fn ($r, string $nama) => collect($r->data())->firstWhere('name', $nama)['contents'] ?? null;

    expect($kiriman)->toHaveCount(2);

    [$teks, $foto] = [$kiriman[0], $kiriman[1]];

    // Gambar menyusul sesudah teks, tanpa keterangan.
    expect($foto->url())->toContain('/bot123:ABC/sendPhoto')
        ->and($foto->hasFile('photo'))->toBeTrue()
        ->and($bagian($foto, 'chat_id'))->toBe('-100777')
        ->and($bagian($foto, 'caption'))->toBeNull();

    expect($teks->url())->toContain('/sendMessage')
        ->and($teks['parse_mode'])->toBe('HTML')
        ->and($teks['text'])->toContain('Laporan Harian</b> · '.CarbonImmutable::yesterday()->locale('id')->translatedFormat('l, d M Y'))
        ->and($teks['text'])->toContain('<b>KEMARIN</b>   Penjualan <b>1</b>');
});

it('membuat gambar PNG selebar 1080 piksel', function () {
    sprLh('LE', '1', 'akad', '2026-09-01', '2026-10-15');

    $gambar = app(LaporanHarianService::class)->gambar(CarbonImmutable::parse('2026-11-29'));
    $ukuran = getimagesizefromstring($gambar[0]['png']);

    expect($gambar)->toHaveCount(1)
        ->and($ukuran[0])->toBe(1080)
        ->and($ukuran['mime'])->toBe('image/png');
});

it('tetap mengirim teks bila gambar gagal dibuat', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => []])]);
    sprLh('LF', '1', 'approved', CarbonImmutable::yesterday()->toDateString());
    $this->mock(GambarLaporanHarian::class)->shouldReceive('buat')->andThrow(new RuntimeException('GD tidak ada'));

    $this->artisan('laporan:harian')
        ->expectsOutputToContain('Gambar tidak dibuat')
        ->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage'));
});

it('gagal dengan pesan jelas bila bot belum diatur', function () {
    Http::fake();
    config(['services.telegram.token' => null]);

    $this->artisan('laporan:harian')
        ->expectsOutputToContain('TELEGRAM_BOT_TOKEN')
        ->assertFailed();

    Http::assertNothingSent();
});

it('melaporkan penolakan dari Telegram', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request: chat not found'], 400)]);

    $this->artisan('laporan:harian')
        ->expectsOutputToContain('chat not found')
        ->assertFailed();
});

it('menemukan id grup dari pesan yang masuk ke bot', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => [
        ['update_id' => 1, 'message' => ['chat' => ['id' => -1009876, 'type' => 'supergroup', 'title' => 'Laporan Harian LMI']]],
        ['update_id' => 2, 'message' => ['chat' => ['id' => -1009876, 'type' => 'supergroup', 'title' => 'Laporan Harian LMI']]],
    ]])]);

    $this->artisan('telegram:cari-chat')
        ->expectsTable(['ID', 'Jenis', 'Nama'], [['-1009876', 'supergroup', 'Laporan Harian LMI']])
        ->assertSuccessful();
});

it('menampilkan alasan bila Telegram menolak saat mencari grup', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Unauthorized'], 401)]);

    $this->artisan('telegram:cari-chat')
        ->expectsOutputToContain('Unauthorized')
        ->assertFailed();
});

it('dijadwalkan tiap pagi pukul 07.00 dan diam selama bot belum diatur', function () {
    $acara = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command ?? '', 'laporan:harian'));

    expect($acara)->not->toBeNull()
        ->and($acara->expression)->toBe('0 7 * * *')
        ->and($acara->filtersPass($this->app))->toBeTrue();

    config(['services.telegram.token' => null]);

    expect($acara->filtersPass($this->app))->toBeFalse();
});
