<?php

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Subcon;
use App\Models\Master\TipeRumah;
use App\Models\Teknik\Spk;
use App\Models\User;
use App\Services\BobotPekerjaanService;
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

/** Halaman Modul Teknik: Bobot Pekerjaan, daftar/form/detail SPK, dan izinnya. */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->subcon = Subcon::create(['nama' => 'CV Rumah Kokoh', 'is_aktif' => true]);

    // Izin alur permintaan SPK & bobot belum dipasang ke peran (10 Des 2026, menunggu contoh
    // SPK dari Teknik) — di sini diberikan langsung sesuai rancangan 30 Nov.
    $this->teknik = User::factory()->create();
    $this->teknik->assignRole('admin-teknik');
    $this->teknik->givePermissionTo(['teknik.bobot.kelola', 'teknik.spk.kelola']);
    $this->direktur = User::factory()->create();
    $this->direktur->assignRole('direktur');
    $this->pm = User::factory()->create();
    $this->pm->assignRole('project-manager');
    $this->pm->givePermissionTo('teknik.spk.setujui');

    session([ProyekAktif::SESI => $this->proyek->id]);
});

function unitHalamanSpk(string $blok, string $nomor): Rumah
{
    return Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'available',
    ]);
}

function isiBobotHalaman(): void
{
    app(BobotPekerjaanService::class)->simpan(test()->tipe, [
        ['kode' => 'I', 'nama' => 'STRUKTUR', 'items' => [
            ['nama' => 'Pondasi', 'bobot' => 40, 'minggu_ke' => 1, 'durasi_minggu' => 2],
            ['nama' => 'Atap', 'bobot' => 60, 'minggu_ke' => 3, 'durasi_minggu' => 2],
        ]],
    ], 'Edit manual', null);
}

it('menyusun bobot pekerjaan langsung di halaman', function () {
    $this->actingAs($this->teknik);

    Livewire::withQueryParams(['proyek' => $this->proyek->id, 'tipe' => $this->tipe->id])
        ->test('pages::teknik.bobot')
        ->call('tambahGrup')
        ->set('grup.0.nama', 'PERSIAPAN')
        ->set('grup.0.items.0.nama', 'Pembersihan lahan')
        ->set('grup.0.items.0.bobot', '100')
        ->assertSet('berubah', true)
        ->call('simpan')
        ->assertHasNoErrors()
        ->assertSet('berubah', false);

    $isi = app(BobotPekerjaanService::class)->isi($this->tipe->fresh());

    expect($isi[0]['kode'])->toBe('I')
        ->and($isi[0]['items'][0]['nama'])->toBe('Pembersihan lahan');
});

it('mengimpor Time Schedule dari halaman bobot', function () {
    $this->actingAs($this->teknik);

    $buku = new Spreadsheet;
    $buku->getActiveSheet()->setTitle('TIME SCHEDULE')->fromArray([
        ['NO', 'URAIAN PEKERJAAN', 'BOBOT %', 'MULAI', 'SELESAI', 'DURASI'],
        ['I', 'PEKERJAAN UTAMA'],
        [1, 'Dinding', 70, 1, 3, 3],
        [2, 'Finishing', 30, 4, 5, 2],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'ts').'.xlsx';
    (new Xlsx($buku))->save($path);

    Livewire::withQueryParams(['proyek' => $this->proyek->id, 'tipe' => $this->tipe->id])
        ->test('pages::teknik.bobot')
        ->set('berkas', UploadedFile::fake()->createWithContent('time-schedule.xlsx', file_get_contents($path)))
        ->call('impor')
        ->assertHasNoErrors()
        ->assertSet('grup.0.items.0.nama', 'Dinding');

    @unlink($path);

    expect(app(BobotPekerjaanService::class)->isi($this->tipe->fresh())[0]['items'][1]['nama'])->toBe('Finishing');
});

it('menyimpan harga borongan tipe dari halaman bobot', function () {
    $this->actingAs($this->teknik);

    Livewire::withQueryParams(['proyek' => $this->proyek->id, 'tipe' => $this->tipe->id])
        ->test('pages::teknik.bobot')
        ->set('hargaBorongan', '95.000.000')
        ->call('simpanHarga');

    expect((float) $this->tipe->fresh()->harga_borongan)->toBe(95_000_000.0);
});

it('membuat permintaan SPK dari form lalu mengajukannya', function () {
    $this->actingAs($this->teknik);
    isiBobotHalaman();
    $this->tipe->update(['harga_borongan' => 90_000_000]);
    $a = unitHalamanSpk('HA', '1');
    $b = unitHalamanSpk('HA', '2');

    Livewire::test('pages::teknik.spk-form')
        ->set('judul', 'Pembangunan blok HA')
        ->set('subconId', $this->subcon->id)
        ->set('tanggalMulai', '2026-12-07')
        ->set('durasiMinggu', '8')
        ->set('lotBaru', 'LOT 5')
        ->call('pilihBlok', 'HA')
        ->assertSet("units.{$a->id}.harga", '90.000.000')
        ->call('simpan', true)
        ->assertHasNoErrors()
        ->assertRedirect();

    $spk = Spk::first();

    expect($spk->status)->toBe('diajukan')
        ->and($spk->units()->count())->toBe(2)
        ->and($spk->lots()->pluck('nama')->all())->toBe(['LOT 5'])
        ->and((float) $spk->nilai_kontrak)->toBe(180_000_000.0);
});

it('menyimpan draft tapi menahan pengajuan yang belum lengkap', function () {
    $this->actingAs($this->teknik);
    $a = unitHalamanSpk('HB', '1');

    Livewire::test('pages::teknik.spk-form')
        ->set('judul', 'Tanpa bobot')
        ->set('subconId', '')
        ->call('pilihUnit', $a->id)
        ->call('simpan', true)
        ->assertNoRedirect()
        ->assertSee('Belum bisa diajukan')
        ->assertSee('Subcon belum dipilih');

    expect(Spk::first()->status)->toBe('draft');
});

it('membolehkan project manager menyetujui sehingga SPK terbit', function () {
    isiBobotHalaman();
    $spk = Spk::create(['proyek_id' => $this->proyek->id, 'judul' => 'Blok HC', 'subcon_id' => $this->subcon->id,
        'tanggal_mulai' => '2026-12-07', 'durasi_minggu' => 4, 'status' => 'diajukan']);
    $spk->units()->create(['rumah_id' => unitHalamanSpk('HC', '1')->id, 'tipe_rumah_id' => $this->tipe->id, 'harga_borongan' => 90_000_000]);

    $this->actingAs($this->pm);
    $this->get(route('teknik.spk.index'))->assertOk()->assertSee('Blok HC');

    Livewire::test('pages::teknik.spk-show', ['id' => $spk->id])
        ->call('setujui')
        ->assertSee('Kurva-S rencana');

    $spk->refresh();
    expect($spk->status)->toBe('terbit')
        ->and($spk->nomor)->toEndWith('/SPK/'.now()->format('m/Y'))
        ->and($spk->jadwal()->count())->toBe(4);
});

it('membolehkan project manager menolak dengan alasan', function () {
    isiBobotHalaman();
    $spk = Spk::create(['proyek_id' => $this->proyek->id, 'judul' => 'Blok HD', 'subcon_id' => $this->subcon->id,
        'tanggal_mulai' => '2026-12-07', 'durasi_minggu' => 4, 'status' => 'diajukan']);

    $this->actingAs($this->pm);

    Livewire::test('pages::teknik.spk-show', ['id' => $spk->id])
        ->set('alasanTolak', 'Harga belum sesuai RAB')
        ->call('tolak')
        ->assertHasNoErrors();

    expect($spk->fresh()->status)->toBe('ditolak')
        ->and($spk->fresh()->alasan_tolak)->toBe('Harga belum sesuai RAB');
});

it('membatasi tiap langkah dengan izinnya', function () {
    $spk = Spk::create(['proyek_id' => $this->proyek->id, 'judul' => 'Blok HE', 'status' => 'diajukan']);

    // Admin Teknik tidak bisa menyetujui permintaannya sendiri.
    $this->actingAs($this->teknik);
    Livewire::test('pages::teknik.spk-show', ['id' => $spk->id])->call('setujui')->assertForbidden();

    // Direktur cukup melihat: tidak menyetujui, tidak menyusun permintaan maupun bobot.
    $this->actingAs($this->direktur);
    $this->get(route('teknik.spk.show', $spk->id))->assertOk();
    Livewire::test('pages::teknik.spk-show', ['id' => $spk->id])->call('setujui')->assertForbidden();
    $this->get(route('teknik.spk.create'))->assertForbidden();
    $this->get(route('teknik.bobot.index'))->assertForbidden();
});
