<?php

use App\Models\Master\Bank;
use App\Models\Master\BiayaTambahanRealisasi;
use App\Models\Master\Booking;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\SprRealisasiPembayaran;
use App\Models\Master\TipeRumah;
use App\Models\User;
use App\Support\BankPengirim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Bank pengirim konsumen (24 Des 2026). Di lapangan semua pembayaran lewat transfer,
 * jadi metode "Transfer" menjadi "Bank Transfer" dengan pilihan bank asal, dan Cash
 * dinonaktifkan dulu. Realisasi lama yang tercatat tunai/cash tetap apa adanya.
 */
beforeEach(function () {
    $this->seed();

    $proyek = Proyek::first();
    $tipe = TipeRumah::where('proyek_id', $proyek->id)->first();

    $sales = Sales::create([
        'kode' => 'SLS-BK', 'nama' => 'Sales Bank', 'is_aktif' => true,
        'dbos_username' => 'sales-bk', 'dbos_password' => 'rahasia123',
    ]);

    $rumah = Rumah::create([
        'proyek_id' => $proyek->id, 'tipe_rumah_id' => $tipe->id,
        'blok' => 'BK', 'nomor_unit' => '01', 'status' => 'available',
    ]);

    $prospect = ProspectCustomer::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id,
        'nama_lengkap' => 'SITI TRANSFER', 'nik' => '3200000000000077',
        'hp' => '628100000077', 'sumber' => 'Walk-in', 'status' => 'finish',
    ]);

    $booking = Booking::create([
        'sales_id' => $sales->id, 'proyek_id' => $proyek->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'tanggal_booking' => now(), 'tanggal_expired' => now()->addDay(), 'status' => 'sukses',
    ]);

    $this->spr = Spr::create([
        'booking_id' => $booking->id, 'sales_id' => $sales->id,
        'prospect_customer_id' => $prospect->id, 'rumah_id' => $rumah->id,
        'kategori' => $tipe->kategori, 'nomor_spr' => 'SPR/2026/12/00900',
        'tanggal_spr' => now()->subMonth(), 'harga_jual' => 198_000_000,
        'total_harga' => 198_000_000, 'um_net' => 15_000_000, 'utj_nominal' => 1_000_000,
        'jenis_pembayaran' => 'kpr', 'status' => 'approved',
    ]);

    $this->bca = Bank::firstOrCreate(['nama' => 'Bank Central Asia (BCA)']);
    $this->seabank = Bank::where('nama', 'SeaBank')->sole();

    $this->finance = User::factory()->create();
    $this->finance->assignRole('finance');
    $this->actingAs($this->finance);
});

function halamanBank()
{
    return Livewire::test('pages::marketing.spr-show', ['id' => test()->spr->id]);
}

it('mewajibkan bank pengirim saat mencatat pembayaran UM', function () {
    halamanBank()
        ->call('openTambahTransaksi')
        ->assertSet('trxMetode', 'transfer')
        ->set('trxTanggal', now()->toDateString())
        ->set('trxJumlah', '5000000')
        ->call('saveTransaksi')
        ->assertHasErrors(['trxBankId' => 'required'])
        ->set('trxBankId', (string) $this->bca->id)
        ->call('saveTransaksi')
        ->assertHasNoErrors();

    $r = SprRealisasiPembayaran::where('spr_id', $this->spr->id)->where('jenis', 'um')->sole();

    expect($r->metode)->toBe('transfer')
        ->and($r->bank_id)->toBe($this->bca->id)
        ->and($r->labelMetode())->toBe('Bank Transfer · BCA');
});

it('menolak metode tunai untuk pembayaran baru', function () {
    halamanBank()
        ->call('openTambahTransaksi')
        ->set('trxTanggal', now()->toDateString())
        ->set('trxJumlah', '5000000')
        ->set('trxMetode', 'tunai')
        ->set('trxBankId', (string) $this->bca->id)
        ->call('saveTransaksi')
        ->assertHasErrors('trxMetode');

    expect(SprRealisasiPembayaran::where('spr_id', $this->spr->id)->where('jenis', 'um')->exists())->toBeFalse();
});

it('mempertahankan metode tunai pada data lama saat dikoreksi', function () {
    $r = SprRealisasiPembayaran::create([
        'spr_id' => $this->spr->id, 'jenis' => 'um', 'tanggal_bayar' => now()->subDay(),
        'jumlah' => 2_000_000, 'nomor_kwitansi' => '90900', 'metode' => 'tunai',
    ]);

    halamanBank()
        ->call('openEditRealisasi', $r->id)
        ->assertSet('editRealisasiMetode', 'tunai')
        ->set('editRealisasiJumlah', '2500000')
        ->call('saveEditRealisasi')
        ->assertHasNoErrors();

    expect($r->fresh())
        ->metode->toBe('tunai')
        ->bank_id->toBeNull()
        ->and((float) $r->fresh()->jumlah)->toBe(2_500_000.0);
});

it('meminta bank saat data tunai lama diubah menjadi Bank Transfer', function () {
    $r = SprRealisasiPembayaran::create([
        'spr_id' => $this->spr->id, 'jenis' => 'um', 'tanggal_bayar' => now()->subDay(),
        'jumlah' => 2_000_000, 'nomor_kwitansi' => '90901', 'metode' => 'tunai',
    ]);

    halamanBank()
        ->call('openEditRealisasi', $r->id)
        ->set('editRealisasiMetode', 'transfer')
        ->call('saveEditRealisasi')
        ->assertHasErrors(['editRealisasiBankId' => 'required_if'])
        ->set('editRealisasiBankId', (string) $this->seabank->id)
        ->call('saveEditRealisasi')
        ->assertHasNoErrors();

    expect($r->fresh())->metode->toBe('transfer')->bank_id->toBe($this->seabank->id);
});

it('mencetak bank pengirim di kuitansi', function () {
    $r = SprRealisasiPembayaran::create([
        'spr_id' => $this->spr->id, 'jenis' => 'um', 'tanggal_bayar' => now()->subDay(),
        'jumlah' => 2_000_000, 'nomor_kwitansi' => '90902', 'metode' => 'transfer', 'bank_id' => $this->bca->id,
    ]);

    $this->get(route('marketing.spr.kuitansi', [$this->spr->id, $r->id]))
        ->assertOk()
        ->assertSee('Transfer · BCA');
});

it('mewajibkan bank pada biaya tambahan, Cash lama tetap bisa dikoreksi', function () {
    halamanBank()
        ->call('openInputBiayaTambahan')
        ->set('btJumlah', '2000000')
        ->set('btMetode', 'cash')
        ->call('saveBiayaTambahan')
        ->assertHasErrors('btMetode')
        ->set('btMetode', 'transfer')
        ->call('saveBiayaTambahan')
        ->assertHasErrors(['btBankId' => 'required_if'])
        ->set('btBankId', (string) $this->bca->id)
        ->call('saveBiayaTambahan')
        ->assertHasNoErrors();

    expect(BiayaTambahanRealisasi::where('rumah_id', $this->spr->rumah_id)->sole())
        ->metode->toBe('transfer')
        ->bank_id->toBe($this->bca->id);

    $lama = BiayaTambahanRealisasi::create([
        'rumah_id' => $this->spr->rumah_id, 'spr_id' => $this->spr->id, 'tanggal_bayar' => now()->subWeek(),
        'nomor_kuitansi' => 'BT-LAMA', 'jumlah' => 1_000_000, 'metode' => 'cash',
    ]);

    halamanBank()
        ->call('openEditBiayaTambahan', $lama->id)
        ->assertSet('btMetode', 'cash')
        ->set('btJumlah', '1500000')
        ->call('saveBiayaTambahan')
        ->assertHasNoErrors();

    expect($lama->fresh())->metode->toBe('cash')->bank_id->toBeNull();
});

it('mewajibkan bank saat Finance mengonfirmasi UTJ', function () {
    $this->spr->update(['status' => 'pending']);

    Livewire::test('pages::finance.penerimaan-konsumen')
        ->call('openKonfirmasi', $this->spr->id)
        ->set('confirmTanggalTransaksi', now()->toDateString())
        ->call('submitKonfirmasi')
        ->assertHasErrors(['confirmBankId' => 'required'])
        ->assertSeeHtml('Pilih bank pengirim konsumen.')
        ->set('confirmBankId', (string) $this->seabank->id)
        ->call('submitKonfirmasi')
        ->assertHasNoErrors();

    expect($this->spr->realisasiPembayaran()->where('jenis', 'bf')->sole())
        ->metode->toBe('transfer')
        ->bank_id->toBe($this->seabank->id);
});

it('mengisi bank realisasi lama dari kata pertama keterangan', function () {
    $buat = fn (string $nomor, string $metode, ?string $keterangan, ?int $bankId = null) => SprRealisasiPembayaran::create([
        'spr_id' => $this->spr->id, 'jenis' => 'um', 'tanggal_bayar' => now()->subDays(3), 'jumlah' => 1_000_000,
        'nomor_kwitansi' => $nomor, 'metode' => $metode, 'keterangan' => $keterangan, 'bank_id' => $bankId,
    ]);

    $bca = $buat('91001', 'transfer', 'BCA 02/12/26');
    $bcaKecil = $buat('91002', 'transfer', 'bca - termin 2');
    $sea = $buat('91003', 'transfer', 'SEABANK 5/12');
    $tidakJelas = $buat('91004', 'transfer', 'Transfer dari ayah');
    $tunai = $buat('91005', 'tunai', 'BCA');
    $sudahAda = $buat('91006', 'transfer', 'BCA', $this->seabank->id);
    $bt = BiayaTambahanRealisasi::create([
        'rumah_id' => $this->spr->rumah_id, 'spr_id' => $this->spr->id, 'tanggal_bayar' => now()->subDays(3),
        'nomor_kuitansi' => 'BT-91', 'jumlah' => 1_000_000, 'metode' => 'transfer', 'keterangan' => 'Mandiri 1/12',
    ]);
    $mandiri = Bank::firstOrCreate(['nama' => 'Bank Mandiri']);

    expect(BankPengirim::isiDariKeterangan())->toBe(['spr_realisasi_pembayaran' => 3, 'biaya_tambahan_realisasi' => 1])
        ->and($bca->fresh()->bank_id)->toBe($this->bca->id)
        ->and($bcaKecil->fresh()->bank_id)->toBe($this->bca->id)
        ->and($sea->fresh()->bank_id)->toBe($this->seabank->id)
        ->and($tidakJelas->fresh()->bank_id)->toBeNull()
        ->and($tunai->fresh()->bank_id)->toBeNull()
        ->and($sudahAda->fresh()->bank_id)->toBe($this->seabank->id)
        ->and($bt->fresh()->bank_id)->toBe($mandiri->id);
});

it('menyusun pemilih bank: yang paling sering dipakai jadi tombol, sisanya dikelompokkan', function () {
    $pemilih = BankPengirim::untukPemilih();
    $kelompok = collect($pemilih['semua'])->groupBy('kelompok')->map(fn ($b) => $b->pluck('pendek')->all());

    expect(array_column($pemilih['populer'], 'pendek'))->toBe(['BCA', 'Mandiri', 'BRI', 'BNI', 'BSI', 'SeaBank', 'OCBC'])
        ->and($kelompok->keys()->all())->toBe(['Bank', 'Bank Digital', 'Dompet Digital'])
        ->and($kelompok['Dompet Digital'])->toBe(['DANA', 'Flip', 'GoPay', 'OVO', 'ShopeePay'])
        ->and($kelompok['Bank Digital'])->toContain('SeaBank', 'Jago', 'Jenius', 'blu');

    $html = halamanBank()->call('openTambahTransaksi')->html();

    expect($html)->toContain('Mandiri')
        ->toContain('Lainnya')
        ->toContain('Cari bank atau dompet digital');
});

it('menyingkat nama bank untuk tampilan', function () {
    expect(BankPengirim::singkat('Bank Central Asia (BCA)'))->toBe('BCA')
        ->and(BankPengirim::singkat('Bank Mandiri'))->toBe('Mandiri')
        ->and(BankPengirim::singkat('Bank OCBC NISP'))->toBe('OCBC')
        ->and(BankPengirim::singkat('Allo Bank'))->toBe('Allo Bank')
        ->and(BankPengirim::singkat('SeaBank'))->toBe('SeaBank')
        ->and(BankPengirim::labelMetode('transfer', 'BCA'))->toBe('Bank Transfer · BCA')
        ->and(BankPengirim::labelMetode('transfer'))->toBe('Bank Transfer')
        ->and(BankPengirim::labelMetode('tunai', 'BCA'))->toBe('Tunai');
});
