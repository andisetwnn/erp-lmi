<?php

use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Sales;
use App\Models\Master\TempatKerja;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Kontak darurat cukup 2. Sejak 8 Des 2026 tidak lagi menjadi syarat FINISH
 * (yang menahan booking), tetapi syarat sebelum link TTD konsumen dibuat —
 * sama seperti tempat kerja. Checklist di model adalah satu-satunya sumber.
 */
beforeEach(function () {
    $this->seed();

    $this->sales = Sales::create([
        'kode' => 'SLS-KD', 'nama' => 'Sales Kontak', 'is_aktif' => true,
        'dbos_username' => 'sales-kd', 'dbos_password' => 'rahasia123',
    ]);
    $this->prospect = ProspectCustomer::create([
        'sales_id' => $this->sales->id, 'proyek_id' => Proyek::first()->id,
        'nama_lengkap' => 'Konsumen Lengkap', 'hp' => '628120000001', 'sumber' => 'Walk-in', 'status' => 'hot',
        'nik' => '3201000000001111', 'npwp' => '12.345.678.9-012.000', 'foto_ktp' => 'prospect-ktp/contoh.jpg',
        'alamat' => 'Jl. Contoh No. 1', 'bi_kol' => '1', 'bi_dbr' => 30,
        'tempat_kerja_id' => TempatKerja::create(['nama' => 'PT Uji Kontak', 'alamat' => 'Jl. Kantor No. 1'])->id,
    ]);
});

function tambahKontak(ProspectCustomer $p, int $jumlah): void
{
    foreach (range(1, $jumlah) as $i) {
        $p->kontakDarurat()->create(['nama' => "Kontak $i", 'hubungan' => 'saudara', 'nomor_telepon' => '62813000000'.$i]);
    }
}

it('meloloskan FINISH tanpa kontak darurat supaya booking tidak tertahan', function () {
    expect($this->prospect->fresh()->readyForFinish())->toBeTrue();
});

it('menahan link TTD kalau kontak darurat baru 1', function () {
    tambahKontak($this->prospect, 1);

    expect($this->prospect->fresh()->missingForTtd())->toBe(['Kontak Darurat (min 2)']);
});

it('meloloskan link TTD dengan 2 kontak darurat dan data kantor lengkap', function () {
    tambahKontak($this->prospect, 2);

    expect($this->prospect->fresh()->missingForTtd())->toBe([]);
});

it('menolak FINISH kalau NIK bukan 16 digit', function () {
    $this->prospect->update(['nik' => '320100000000111']);

    expect($this->prospect->fresh()->missingForFinish())->toBe(['NIK 16 digit']);
});

it('menyiapkan 2 baris kontak darurat di form tambah calon konsumen', function () {
    Livewire::actingAs($this->sales, 'sales')
        ->test('pages::dbos.database.form')
        ->assertCount('kontakDarurat', ProspectCustomer::MIN_KONTAK_DARURAT)
        ->assertSee('Min 2 sebelum TTD konsumen');
});
