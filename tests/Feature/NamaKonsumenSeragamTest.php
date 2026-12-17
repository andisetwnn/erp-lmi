<?php

use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Sales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Nama konsumen seragam huruf besar (16 Des 2026): dari jalur mana pun nama disimpan
 * huruf besar dengan spasi rapi, dan nama lama dirapikan oleh migration.
 */
beforeEach(function () {
    $this->seed();
    $this->sales = Sales::create([
        'kode' => 'SLS-NM', 'nama' => 'Sales Nama', 'is_aktif' => true,
        'dbos_username' => 'sales-nm', 'dbos_password' => 'rahasia123',
    ]);
});

function konsumenNama(string $nama): ProspectCustomer
{
    return ProspectCustomer::create([
        'sales_id' => test()->sales->id, 'proyek_id' => Proyek::first()->id, 'nama_lengkap' => $nama,
        'nik' => (string) random_int(3200000000000000, 3299999999999999), 'hp' => '628100009999', 'sumber' => 'Walk-in', 'status' => 'cold',
    ]);
}

it('menyimpan nama konsumen dalam huruf besar dengan spasi rapi', function () {
    expect(konsumenNama('  Benni  adhitya Suhartono, S.Pi ')->fresh()->nama_lengkap)->toBe('BENNI ADHITYA SUHARTONO, S.PI')
        ->and(konsumenNama('siti nur’aini')->fresh()->nama_lengkap)->toBe('SITI NUR’AINI');

    $konsumen = konsumenNama('BUDI SANTOSO');
    $konsumen->update(['nama_lengkap' => 'Budi Santoso Wijaya']);

    expect($konsumen->fresh()->nama_lengkap)->toBe('BUDI SANTOSO WIJAYA');
});

it('menyeragamkan nama konsumen lama lewat migration', function () {
    $lama = konsumenNama('MIFTAHUDIN');
    DB::table('prospect_customer')->where('id', $lama->id)->update(['nama_lengkap' => 'Miftahudin  Al Fathir']);
    $sudah = konsumenNama('IMAM SYAMSUDDIN');

    (require database_path('migrations/2026_12_16_111934_seragamkan_nama_konsumen_huruf_besar.php'))->up();

    expect($lama->fresh()->nama_lengkap)->toBe('MIFTAHUDIN AL FATHIR')
        ->and($sudah->fresh()->nama_lengkap)->toBe('IMAM SYAMSUDDIN');
});
