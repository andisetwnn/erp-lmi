<?php

use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\TipeRumah;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Cetakan SPR: UM yang dibayar konsumen tampil di baris "UM Sendiri" pada kolom
 * kategorinya; "Diskon UM" dikosongkan dulu (keputusan 30 Nov 2026) — dulu angka
 * UM Sendiri salah tampil sebagai Diskon UM.
 */
beforeEach(function () {
    $this->seed();

    $proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $proyek->id)->first();
    $sales = Sales::create(['kode' => 'SLS-DK', 'nama' => 'Sales Dokumen', 'is_aktif' => true,
        'dbos_username' => 'sales-dk', 'dbos_password' => 'rahasia123']);
    $rumah = Rumah::create(['proyek_id' => $proyek->id, 'tipe_rumah_id' => $tipe->id,
        'blok' => 'DK', 'nomor_unit' => '01', 'status' => 'available']);
    $prospect = ProspectCustomer::create(['sales_id' => $sales->id, 'proyek_id' => $proyek->id,
        'nama_lengkap' => 'KONSUMEN DOKUMEN', 'hp' => '628100005555', 'sumber' => 'Walk-in', 'status' => 'finish']);
    $booking = Booking::create(['sales_id' => $sales->id, 'proyek_id' => $proyek->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses']);

    $this->spr = Spr::create(['booking_id' => $booking->id, 'sales_id' => $sales->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'kategori' => 'subsidi', 'nomor_spr' => 'SPR/2026/11/00900', 'tanggal_spr' => now(),
        'harga_jual' => 185_000_000, 'total_harga' => 185_000_000, 'um_net' => 10_000_000,
        'utj_nominal' => 1_000_000, 'jenis_pembayaran' => 'kpr', 'status' => 'approved']);
});

it('menampilkan UM yang dibayar konsumen di baris UM Sendiri, bukan Diskon UM', function () {
    $teks = preg_replace('/\s+/', ' ', strip_tags(view('exports.spr-print', ['spr' => $this->spr, 'isPreview' => true])->render()));

    expect($teks)->toMatch('/UM Sendiri : Rp 10\.000\.000/')
        ->and($teks)->toMatch('/Diskon UM : \(Rp\. \)/')
        ->and($teks)->not->toContain('(Rp 10.000.000)');
});
