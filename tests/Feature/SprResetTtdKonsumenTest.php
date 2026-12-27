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
use App\Support\ProyekAktif;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/**
 * Keputusan 30 Nov 2026: Marketing masih boleh mengubah data konsumen sebelum
 * e-Materai ditempel, dan boleh mereset tanda tangan konsumen supaya konsumen
 * tanda tangan ulang. Begitu e-Materai ditempel, data dan TTD terkunci.
 */
beforeEach(function () {
    $this->seed();
    Storage::fake('public');
    Storage::fake('private');

    $this->proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();

    $this->sales = Sales::create([
        'kode' => 'SLS-RT', 'nama' => 'Sales Reset', 'telepon' => '081200000009', 'is_aktif' => true,
        'dbos_username' => 'sales-rt', 'dbos_password' => 'rahasia123',
    ]);
    $rumah = Rumah::create([
        'proyek_id' => $this->proyek->id, 'tipe_rumah_id' => $tipe->id,
        'blok' => 'RT', 'nomor_unit' => '10', 'status' => 'available',
    ]);
    $kantor = TempatKerja::create(['nama' => 'PT Uji Reset', 'alamat' => 'Jl. Sudirman No. 1']);
    $this->prospect = ProspectCustomer::create([
        'sales_id' => $this->sales->id, 'proyek_id' => $this->proyek->id,
        'nama_lengkap' => 'SUCI FATIMAH', 'hp' => '628120000009', 'sumber' => 'Walk-in', 'status' => 'finish',
        'nik' => '3201000000009999', 'npwp' => '12.345.678.9-012.000', 'tempat_kerja_id' => $kantor->id,
        'alamat' => 'Jl. Contoh No. 9', 'bi_kol' => '1', 'bi_dbr' => 30,
    ]);
    foreach ([1, 2] as $i) {
        $this->prospect->kontakDarurat()->create(['nama' => "Kontak $i", 'hubungan' => 'saudara', 'nomor_telepon' => '62813000000'.$i]);
    }
    $booking = Booking::create([
        'sales_id' => $this->sales->id, 'proyek_id' => $this->proyek->id, 'prospect_customer_id' => $this->prospect->id,
        'rumah_id' => $rumah->id, 'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    Storage::disk('private')->put('konsumen-ttd/spr-lama.png', 'ttd');
    $this->spr = Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $this->sales->id, 'prospect_customer_id' => $this->prospect->id,
        'rumah_id' => $rumah->id, 'kategori' => $tipe->kategori, 'nomor_spr' => 'SPR/2026/10/00296',
        'tanggal_spr' => now(), 'harga_jual' => 198_000_000, 'total_harga' => 198_000_000,
        'um_net' => 15_000_000, 'utj_nominal' => 0, 'jenis_pembayaran' => 'kpr', 'status' => 'approved',
        'pm_approved_at' => now(), 'konsumen_signed_at' => now(), 'konsumen_ttd_path' => 'konsumen-ttd/spr-lama.png',
    ]);
});

function halamanSprReset()
{
    return Livewire::actingAs(test()->sales, 'sales')
        ->test('pages::dbos.spr.show', ['id' => test()->spr->id]);
}

function formKonsumenReset()
{
    return Livewire::actingAs(test()->sales, 'sales')
        ->test('pages::dbos.database.form', ['id' => test()->prospect->id]);
}

function tempelMaterai(Spr $spr): void
{
    $spr->update(['materai_stamped_at' => now(), 'spr_finalized_at' => now()]);
}

it('mereset tanda tangan konsumen sebelum e-Materai lalu bisa membuat link TTD baru', function () {
    halamanSprReset()
        ->assertSee('Reset Tanda Tangan')
        ->call('resetTtdKonsumen')
        ->call('generateSigningLink');

    $spr = $this->spr->fresh();

    expect($spr->konsumen_signed_at)->toBeNull()
        ->and($spr->konsumen_ttd_path)->toBeNull()
        ->and($spr->konsumen_signing_link_hash)->not->toBeNull();

    // Gambar TTD lama tetap disimpan sebagai jejak.
    Storage::disk('private')->assertExists('konsumen-ttd/spr-lama.png');

    $log = Activity::where('event', 'konsumen.ttd_direset')->sole();
    expect($log->properties['ttd_lama'])->toBe('konsumen-ttd/spr-lama.png')
        ->and($log->causer?->is($this->sales))->toBeTrue();
});

it('menolak reset tanda tangan setelah e-Materai ditempel', function () {
    tempelMaterai($this->spr);

    halamanSprReset()
        ->assertDontSee('Reset Tanda Tangan')
        ->call('resetTtdKonsumen');

    expect($this->spr->fresh()->konsumen_signed_at)->not->toBeNull()
        ->and(Activity::where('event', 'konsumen.ttd_direset')->exists())->toBeFalse();
});

it('membolehkan Marketing mengubah data sebelum e-Materai, dan TTD direset kalau nama berubah', function () {
    formKonsumenReset()
        ->assertSee('Konsumen sudah tanda tangan SPR')
        ->set('namaLengkap', 'DANANG KUNTORO ADJI')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('dbos.database.index'));

    expect($this->prospect->fresh()->nama_lengkap)->toBe('DANANG KUNTORO ADJI')
        ->and($this->spr->fresh()->konsumen_signed_at)->toBeNull()
        ->and(session('toast'))->toContain('SPR #00296 direset');
});

it('tidak mereset TTD kalau yang diubah bukan nama atau NIK', function () {
    formKonsumenReset()
        ->set('hp', '81299998888')
        ->call('save')
        ->assertHasNoErrors();

    expect($this->prospect->fresh()->hp)->toBe('6281299998888')
        ->and($this->spr->fresh()->konsumen_signed_at)->not->toBeNull();
});

it('mengunci data konsumen setelah e-Materai ditempel', function () {
    tempelMaterai($this->spr);

    formKonsumenReset()
        ->assertSee('Data konsumen terkunci')
        ->assertDontSee('Simpan Data')
        ->set('namaLengkap', 'NAMA LAIN')
        ->call('save')
        ->assertNoRedirect();

    expect($this->prospect->fresh()->nama_lengkap)->toBe('SUCI FATIMAH')
        ->and($this->spr->fresh()->konsumen_signed_at)->not->toBeNull();
});

it('menolak nama lengkap berisi dua orang', function (string $nama) {
    formKonsumenReset()
        ->set('namaLengkap', $nama)
        ->call('save')
        ->assertHasErrors(['namaLengkap' => 'not_regex']);

    expect($this->prospect->fresh()->nama_lengkap)->toBe('SUCI FATIMAH');
})->with(['DANANG KUNTORO ADJI/ SUCI FATIMAH', 'DANANG & SUCI']);

it('menolak e-Materai kalau TTD konsumen direset selagi jendela unggah terbuka', function () {
    $keuangan = User::factory()->create();
    $keuangan->assignRole('finance');
    session([ProyekAktif::SESI => $this->proyek->id]);

    $halaman = Livewire::actingAs($keuangan)
        ->test('pages::finance.tempel-materai')
        ->call('openMateraiUpload', $this->spr->id)
        ->assertSet('materaiSprId', $this->spr->id);

    $this->spr->resetTtdKonsumen('Direset Marketing dari DBOS');

    $halaman->set('materaiFile', UploadedFile::fake()->create('spr.pdf', 100, 'application/pdf'))
        ->call('submitMateraiUpload');

    expect($this->spr->fresh()->materai_stamped_at)->toBeNull()
        ->and(Storage::disk('private')->allFiles('spr-materai'))->toBe([]);
});
