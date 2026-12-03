<?php

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\TipeRumah;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Pencarian unit lewat kode yang diketik pengguna.
 *
 * Unit yang sama ditulis dengan banyak cara — "CD-20", "CD20", "cd 20",
 * "CD-020" — sementara blok dan nomor tersimpan di dua kolom. Keluhan aslinya
 * (3 Des 2026): mengetik "CD-20" di kotak cari tidak menemukan unit CD-20.
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();

    $this->admin = User::factory()->create();
    $this->admin->assignRole('super-admin');
    $this->actingAs($this->admin);
});

function unitCari(string $blok, string $nomor): Rumah
{
    return Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'available',
    ]);
}

it('mengurai kata kunci berbentuk kode unit ke blok dan nomor baku', function (string $kata) {
    expect(Rumah::uraiKodeUnit($kata))->toBe(['CD', '20']);
})->with(['CD-20', 'CD20', 'cd 20', 'cd-20', ' CD - 020 ']);

it('tidak menganggap kata kunci lain sebagai kode unit', function (string $kata) {
    expect(Rumah::uraiKodeUnit($kata))->toBeNull();
})->with(['CD', '20', 'BUDI', 'SPR/2026/07/0190', '3201000000000101']);

it('menemukan persis unit yang dimaksud', function () {
    $cd20 = unitCari('CD', '20');
    unitCari('CD', '2');
    unitCari('CD', '200');
    unitCari('CA', '20');

    foreach (['CD-20', 'CD20', 'cd 20', 'CD-020'] as $kata) {
        expect(Rumah::cariKodeUnit($kata)->pluck('id')->all())->toBe([$cd20->id]);
    }
});

it('tidak menemukan apa pun bila kata kunci bukan kode unit', function () {
    unitCari('CD', '20');

    // Aman dipasang di orWhereHas: kata kunci nama tidak membuat semua unit cocok.
    expect(Rumah::cariKodeUnit('BUDI')->count())->toBe(0);
});

it('menemukan unit di Master Rumah dengan berbagai penulisan kode', function () {
    $cd20 = unitCari('CD', '20');
    unitCari('CD', '21');

    foreach (['CD-20', 'CD20', 'cd 20'] as $kata) {
        $halaman = Livewire::test('pages::master.rumah')
            ->set('selectedProyekId', $this->proyek->id)
            ->set('search', $kata);

        expect($halaman->viewData('rumahs')->pluck('id')->all())->toBe([$cd20->id]);
    }

    // Pencarian per blok tetap seperti semula.
    $halaman = Livewire::test('pages::master.rumah')
        ->set('selectedProyekId', $this->proyek->id)
        ->set('search', 'CD');

    expect($halaman->viewData('rumahs')->total())->toBe(2);
});
