<?php

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Subcon;
use App\Models\Master\TipeRumah;
use App\Models\Teknik\BobotPekerjaanVersi;
use App\Models\Teknik\Spk;
use App\Models\Teknik\SpkUnitTahapan;
use App\Models\User;
use App\Services\BobotPekerjaanService;
use App\Services\SpkService;
use App\Support\TahapProgres;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

/**
 * Wadah Modul Teknik: bobot pekerjaan per tipe dan penerbitan SPK (alur DDM),
 * dengan salinan bobot & jadwal kurva-S saat terbit (meniru Opname Teknik Delta).
 */
beforeEach(function () {
    $this->seed();

    $this->proyek = Proyek::first();
    $this->tipe = TipeRumah::where('proyek_id', $this->proyek->id)->first();
    $this->subcon = Subcon::create(['nama' => 'CV Bangun Jaya', 'is_aktif' => true]);
    $this->admin = User::factory()->create();
    $this->bobot = app(BobotPekerjaanService::class);
    $this->spk = app(SpkService::class);
});

/** Tiga pekerjaan, total 100: 20% minggu 1, 30% minggu 2–3, 50% minggu 3–4. */
function bobotContoh(): array
{
    return [
        ['kode' => 'I', 'nama' => 'PERSIAPAN', 'items' => [
            ['nama' => 'Pembersihan', 'bobot' => 20, 'minggu_ke' => 1, 'durasi_minggu' => 1],
        ]],
        ['kode' => 'II', 'nama' => 'STRUKTUR', 'items' => [
            ['nama' => 'Pondasi', 'bobot' => 30, 'minggu_ke' => 2, 'durasi_minggu' => 2],
            ['nama' => 'Atap', 'bobot' => 50, 'minggu_ke' => 3, 'durasi_minggu' => 2,
                'pecahan' => [['persen' => 50, 'nama' => 'Rangka'], ['persen' => 100, 'nama' => 'Genteng']]],
        ]],
    ];
}

function unitSpk(string $blok, string $nomor): Rumah
{
    return Rumah::create([
        'proyek_id' => test()->proyek->id, 'tipe_rumah_id' => test()->tipe->id,
        'blok' => $blok, 'nomor_unit' => $nomor, 'status' => 'available',
    ]);
}

function draftSpk(array $rumah, array $ubah = []): Spk
{
    return test()->spk->simpan(null, test()->proyek, array_merge([
        'judul' => 'Pembangunan LOT 3',
        'subcon_id' => test()->subcon->id,
        'tanggal_mulai' => '2026-12-07',
        'durasi_minggu' => 12,
    ], $ubah), array_map(fn (Rumah $r) => ['rumah_id' => $r->id, 'lot' => 'LOT 3', 'harga_borongan' => 95_000_000], $rumah), test()->admin->id);
}

it('menyimpan bobot pekerjaan beserta riwayat versinya', function () {
    $this->bobot->simpan($this->tipe, bobotContoh(), 'Edit manual', $this->admin->id);

    $isi = $this->bobot->isi($this->tipe->fresh());

    expect($isi)->toHaveCount(2)
        ->and($isi[1]['items'])->toHaveCount(2)
        ->and(BobotPekerjaanService::total($isi))->toBe(100.0)
        ->and(BobotPekerjaanVersi::where('tipe_rumah_id', $this->tipe->id)->count())->toBe(1);

    $this->bobot->simpan($this->tipe, [bobotContoh()[0]], 'Edit manual', $this->admin->id);
    $versiAwal = BobotPekerjaanVersi::where('tipe_rumah_id', $this->tipe->id)->oldest('id')->first();
    $this->bobot->pulihkan($versiAwal, $this->admin->id);

    expect(BobotPekerjaanService::total($this->bobot->isi($this->tipe->fresh())))->toBe(100.0);
});

it('mengimpor sheet TIME SCHEDULE dari Excel', function () {
    $buku = new Spreadsheet;
    $sheet = $buku->getActiveSheet()->setTitle('TIME SCHEDULE');
    $sheet->fromArray([
        ['TIME SCHEDULE PEKERJAAN RUMAH'],
        ['NO', 'URAIAN PEKERJAAN', 'BOBOT %', 'MULAI', 'SELESAI', 'DURASI'],
        ['I', 'PEKERJAAN PERSIAPAN'],
        [1, 'Pembersihan lahan', 2, 1, 1, 1],
        [2, 'Bouwplank', 3, 1, 2, 2],
        ['II', 'PONDASI'],
        [1, 'Galian', 15, 2, 3, 2],
        ['III', 'PEKERJAAN ATAP', 80, 3, 6, 4],
    ]);
    $path = tempnam(sys_get_temp_dir(), 'ts').'.xlsx';
    (new Xlsx($buku))->save($path);

    $total = $this->bobot->imporTimeSchedule($this->tipe, $path, $this->admin->id);
    $isi = $this->bobot->isi($this->tipe->fresh());
    @unlink($path);

    expect($total)->toBe(100.0)
        ->and(array_column($isi, 'nama'))->toBe(['PEKERJAAN PERSIAPAN', 'PONDASI', 'PEKERJAAN ATAP'])
        // Grup yang langsung berbobot menjadi satu pekerjaan tunggal.
        ->and($isi[2]['items'][0])->toMatchArray(['nama' => 'PEKERJAAN ATAP', 'bobot' => 80.0, 'minggu_ke' => 3, 'durasi_minggu' => 4])
        ->and($isi[0]['items'][1]['durasi_minggu'])->toBe(2);
});

it('menentukan tahap checklist dari pecahan atau dari bobot × durasi', function () {
    expect(array_column(TahapProgres::untuk(20, 1), 'persen'))->toBe([25, 50, 75, 100])
        ->and(array_column(TahapProgres::untuk(2, 2), 'persen'))->toBe([50, 100])
        ->and(array_column(TahapProgres::untuk(1, 1), 'persen'))->toBe([100])
        ->and(TahapProgres::untuk(1, 1, [['persen' => 40, 'nama' => 'Rangka'], ['persen' => 100, 'nama' => 'Tutup']]))
        ->toBe([['persen' => 40, 'nama' => 'Rangka'], ['persen' => 100, 'nama' => 'Tutup']]);
});

it('menyimpan permintaan SPK dengan nilai kontrak dari harga borongan', function () {
    $spk = draftSpk([unitSpk('SA', '1'), unitSpk('SA', '2')]);

    expect($spk->status)->toBe('draft')
        ->and($spk->nomor)->toBeNull()
        ->and((float) $spk->nilai_kontrak)->toBe(190_000_000.0)
        ->and($spk->target_selesai->toDateString())->toBe('2027-02-28')
        ->and($spk->lots()->pluck('nama')->all())->toBe(['LOT 3']);
});

it('menolak pengajuan yang belum lengkap atau unitnya sudah dipegang SPK lain', function () {
    $this->bobot->simpan($this->tipe, bobotContoh(), 'Edit manual', $this->admin->id);
    $a = unitSpk('SB', '1');

    $pertama = draftSpk([$a]);
    $this->spk->ajukan($pertama, $this->admin->id);

    $kedua = draftSpk([$a], ['subcon_id' => null]);

    try {
        $this->spk->ajukan($kedua, $this->admin->id);
        $this->fail('Seharusnya ditolak.');
    } catch (ValidationException $e) {
        $pesan = implode(' ', $e->errors()['spk']);
        expect($pesan)->toContain('Subcon belum dipilih')
            ->and($pesan)->toContain('SB-01 sudah ada di Permintaan #'.$pertama->id);
    }

    expect($kedua->fresh()->status)->toBe('draft');
});

it('meminta bobot pekerjaan tipe sebelum SPK diajukan', function () {
    $spk = draftSpk([unitSpk('SC', '1')]);

    expect(fn () => $this->spk->ajukan($spk, $this->admin->id))
        ->toThrow(ValidationException::class);
    expect($this->spk->periksa($spk))->toContain("Tipe {$this->tipe->tipe} belum punya bobot pekerjaan.");
});

it('menerbitkan SPK: nomor, salinan bobot per unit, dan jadwal kurva-S', function () {
    $this->travelTo(now()->setDate(2026, 12, 1));
    $this->bobot->simpan($this->tipe, bobotContoh(), 'Edit manual', $this->admin->id);
    $spk = draftSpk([unitSpk('SD', '1'), unitSpk('SD', '2')]);

    $this->spk->ajukan($spk, $this->admin->id);
    $terbit = $this->spk->setujui($spk, $this->admin->id);

    expect($terbit->status)->toBe('terbit')
        ->and($terbit->nomor)->toBe('1/GA/SPK/12/2026')
        ->and($terbit->tanggal_spk->toDateString())->toBe('2026-12-01')
        ->and(SpkUnitTahapan::whereIn('spk_unit_id', $terbit->units()->pluck('id'))->count())->toBe(6);

    // 20% di minggu 1, 15%+15% pondasi di minggu 2–3, 25%+25% atap di minggu 3–4.
    expect($terbit->jadwal()->pluck('rencana_kumulatif')->map(fn ($v) => (float) $v)->all())->toBe([20.0, 35.0, 75.0, 100.0])
        ->and($terbit->jadwal()->first()->tanggal_mulai->toDateString())->toBe('2026-12-07');

    // Master bobot yang berubah sesudah terbit tidak menggeser SPK.
    $this->bobot->simpan($this->tipe, [bobotContoh()[0]], 'Edit manual', $this->admin->id);
    expect(SpkUnitTahapan::whereIn('spk_unit_id', $terbit->units()->pluck('id'))->count())->toBe(6);

    // Target rencana = kumulatif minggu terakhir yang sudah lewat penuh (minggu 2 berakhir 20 Des).
    expect($terbit->targetPada('2026-12-20'))->toBe(20.0)
        ->and($terbit->targetPada('2026-12-21'))->toBe(35.0);
});

it('menolak permintaan dan membolehkannya diperbaiki lalu diajukan ulang', function () {
    $this->bobot->simpan($this->tipe, bobotContoh(), 'Edit manual', $this->admin->id);
    $spk = draftSpk([unitSpk('SE', '1')]);
    $this->spk->ajukan($spk, $this->admin->id);

    $this->spk->tolak($spk, 'Harga terlalu tinggi', $this->admin->id);
    $spk->refresh();

    expect($spk->status)->toBe('ditolak')
        ->and($spk->alasan_tolak)->toBe('Harga terlalu tinggi')
        ->and($spk->bisaDiubah())->toBeTrue();

    $this->spk->ajukan($spk, $this->admin->id);
    expect($spk->fresh()->status)->toBe('diajukan')
        ->and($spk->fresh()->alasan_tolak)->toBeNull();
});

it('tidak membolehkan SPK terbit diubah atau dihapus', function () {
    $this->bobot->simpan($this->tipe, bobotContoh(), 'Edit manual', $this->admin->id);
    $spk = draftSpk([unitSpk('SF', '1')]);
    $this->spk->ajukan($spk, $this->admin->id);
    $this->spk->setujui($spk, $this->admin->id);

    expect(fn () => $this->spk->simpan($spk->fresh(), $this->proyek, ['judul' => 'Ubah', 'subcon_id' => null, 'tanggal_mulai' => null, 'durasi_minggu' => null], [], $this->admin->id))
        ->toThrow(ValidationException::class)
        ->and(fn () => $this->spk->hapus($spk->fresh()))->toThrow(ValidationException::class);
});
