<?php

namespace App\Services;

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Teknik\Spk;
use App\Models\Teknik\SpkUnit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Penerbitan SPK pembangunan.
 *
 * Alur DDM: permintaan (draft) → diajukan → disetujui = terbit, atau ditolak lalu
 * diperbaiki. Saat terbit, bobot pekerjaan tipe disalin ke tiap unit dan jadwal
 * kurva-S dibangun — keduanya meniru Opname Teknik Delta (SpkJadwal::pastikan),
 * sehingga perubahan master bobot sesudahnya tidak menggeser SPK berjalan.
 */
class SpkService
{
    public function __construct(private BobotPekerjaanService $bobot) {}

    /**
     * Simpan permintaan SPK baru atau perubahan draft. Unit disusun ulang seluruhnya —
     * aman karena draft belum punya progres.
     *
     * @param  array{judul: string, subcon_id: ?int, tanggal_mulai: ?string, durasi_minggu: ?int, catatan?: ?string, ketentuan?: ?array}  $data
     * @param  list<array{rumah_id: int, lot?: ?string, harga_borongan: float|int|string, tambahan?: ?array}>  $units
     */
    public function simpan(?Spk $spk, Proyek $proyek, array $data, array $units, ?int $userId): Spk
    {
        if ($spk && ! $spk->bisaDiubah()) {
            throw ValidationException::withMessages(['spk' => 'SPK ini sudah diajukan atau terbit, isinya tidak bisa diubah lagi.']);
        }

        return DB::transaction(function () use ($spk, $proyek, $data, $units, $userId) {
            $spk ??= new Spk(['proyek_id' => $proyek->id, 'jenis' => 'rumah', 'status' => 'draft', 'created_by_user_id' => $userId]);

            $mulai = filled($data['tanggal_mulai'] ?? null) ? CarbonImmutable::parse($data['tanggal_mulai']) : null;
            $durasi = filled($data['durasi_minggu'] ?? null) ? max(1, (int) $data['durasi_minggu']) : null;

            $spk->fill([
                'judul' => trim($data['judul']),
                'subcon_id' => $data['subcon_id'] ?: null,
                'tanggal_mulai' => $mulai,
                'durasi_minggu' => $durasi,
                'target_selesai' => $mulai && $durasi ? $mulai->addWeeks($durasi)->subDay() : null,
                'catatan' => filled($data['catatan'] ?? null) ? trim($data['catatan']) : null,
                'ketentuan' => $data['ketentuan'] ?? $spk->ketentuan ?? Spk::KETENTUAN_BAWAAN,
            ])->save();

            $spk->units()->delete();
            $spk->lots()->delete();

            $lot = [];
            $rumah = Rumah::with('tipeRumah')->where('proyek_id', $proyek->id)
                ->whereIn('id', array_column($units, 'rumah_id'))->get()->keyBy('id');

            foreach ($units as $u) {
                $r = $rumah[$u['rumah_id']] ?? null;

                if (! $r) {
                    continue;
                }

                $namaLot = trim((string) ($u['lot'] ?? '')) ?: 'LOT 1';
                $lot[$namaLot] ??= $spk->lots()->create(['nama' => $namaLot, 'urutan' => count($lot)])->id;

                $spk->units()->create([
                    'spk_lot_id' => $lot[$namaLot],
                    'rumah_id' => $r->id,
                    'tipe_rumah_id' => $r->tipe_rumah_id,
                    'tipe_nama' => $r->tipeRumah?->tipe,
                    'harga_borongan' => round((float) $u['harga_borongan'], 2),
                    'tambahan' => collect($u['tambahan'] ?? [])
                        ->filter(fn ($t) => filled($t['nama'] ?? null) && (float) ($t['nominal'] ?? 0) > 0)
                        ->map(fn ($t) => ['nama' => trim($t['nama']), 'nominal' => round((float) $t['nominal'], 2)])
                        ->values()->all() ?: null,
                ]);
            }

            $spk->nilai_kontrak = round($spk->units()->get()->sum(fn (SpkUnit $u) => $u->totalBorongan()), 2);
            $spk->save();

            return $spk;
        });
    }

    /**
     * Hal yang menghalangi SPK diajukan atau disetujui.
     *
     * @return list<string>
     */
    public function periksa(Spk $spk): array
    {
        $masalah = [];
        $units = $spk->units()->with(['rumah', 'tipeRumah'])->get();

        if (blank($spk->subcon_id)) {
            $masalah[] = 'Subcon belum dipilih.';
        }

        if (! $spk->tanggal_mulai || ! $spk->durasi_minggu) {
            $masalah[] = 'Tanggal mulai dan durasi pekerjaan belum diisi.';
        }

        if ($units->isEmpty()) {
            $masalah[] = 'Belum ada unit di SPK ini.';
        }

        foreach ($units->where('harga_borongan', '<=', 0) as $u) {
            $masalah[] = "Harga borongan {$u->rumah?->kode_unit} masih 0.";
        }

        $dipegang = SpkUnit::with(['rumah', 'spk'])
            ->whereIn('rumah_id', $units->pluck('rumah_id'))
            ->where('spk_id', '!=', $spk->id)
            ->whereHas('spk', fn ($q) => $q->whereIn('status', Spk::STATUS_MEMEGANG_UNIT))
            ->get();

        foreach ($dipegang as $u) {
            $masalah[] = "{$u->rumah?->kode_unit} sudah ada di {$u->spk->label()}.";
        }

        foreach ($units->pluck('tipeRumah')->filter()->unique('id') as $tipe) {
            if ($this->bobot->isi($tipe) === []) {
                $masalah[] = "Tipe {$tipe->tipe} belum punya bobot pekerjaan.";
            }
        }

        return $masalah;
    }

    public function ajukan(Spk $spk, ?int $userId): void
    {
        DB::transaction(function () use ($spk, $userId) {
            $spk = Spk::whereKey($spk->id)->lockForUpdate()->firstOrFail();

            if (! $spk->bisaDiubah()) {
                throw ValidationException::withMessages(['spk' => 'SPK ini sudah diajukan.']);
            }

            $this->tolakBilaBermasalah($spk);

            $spk->update([
                'status' => 'diajukan',
                'diajukan_at' => now(),
                'diajukan_by_user_id' => $userId,
                'alasan_tolak' => null,
                'ditolak_at' => null,
                'ditolak_by_user_id' => null,
            ]);
        });
    }

    /** Setujui = terbitkan: nomor, salinan bobot per unit, dan jadwal kurva-S. */
    public function setujui(Spk $spk, ?int $userId): Spk
    {
        return DB::transaction(function () use ($spk, $userId) {
            $spk = Spk::whereKey($spk->id)->lockForUpdate()->firstOrFail();

            if ($spk->status !== 'diajukan') {
                throw ValidationException::withMessages(['spk' => 'Hanya SPK yang sedang diajukan yang bisa disetujui.']);
            }

            $this->tolakBilaBermasalah($spk);

            $hari = CarbonImmutable::today();
            $spk->update([
                'nomor' => $this->nomorBerikutnya($spk->proyek, $hari),
                'tanggal_spk' => $hari,
                'status' => 'terbit',
                'disetujui_at' => now(),
                'disetujui_by_user_id' => $userId,
            ]);

            $this->salinTahapan($spk);
            $this->bangunJadwal($spk);

            return $spk->fresh();
        });
    }

    public function tolak(Spk $spk, string $alasan, ?int $userId): void
    {
        DB::transaction(function () use ($spk, $alasan, $userId) {
            $spk = Spk::whereKey($spk->id)->lockForUpdate()->firstOrFail();

            if ($spk->status !== 'diajukan') {
                throw ValidationException::withMessages(['spk' => 'Hanya SPK yang sedang diajukan yang bisa ditolak.']);
            }

            $spk->update([
                'status' => 'ditolak',
                'alasan_tolak' => trim($alasan),
                'ditolak_at' => now(),
                'ditolak_by_user_id' => $userId,
            ]);
        });
    }

    public function hapus(Spk $spk): void
    {
        if (! $spk->bisaDiubah()) {
            throw ValidationException::withMessages(['spk' => 'SPK yang sudah diajukan atau terbit tidak bisa dihapus.']);
        }

        $spk->delete();
    }

    /** Nomor urut per proyek per bulan: 1/GA/SPK/11/2026 (pola Rencana Akad). */
    public function nomorBerikutnya(Proyek $proyek, CarbonImmutable $tanggal): string
    {
        Proyek::whereKey($proyek->id)->lockForUpdate()->first();

        $urut = Spk::where('proyek_id', $proyek->id)->whereNotNull('nomor')
            ->whereYear('tanggal_spk', $tanggal->year)->whereMonth('tanggal_spk', $tanggal->month)
            ->count() + 1;

        return sprintf('%d/%s/SPK/%02d/%d', $urut, $proyek->kode_surat ?: 'XX', $tanggal->month, $tanggal->year);
    }

    /** Salin bobot pekerjaan tipe ke unit yang belum punya tahapan. */
    public function salinTahapan(Spk $spk): void
    {
        $perTipe = [];

        foreach ($spk->units()->with('tipeRumah')->withCount('tahapan')->get() as $u) {
            if ($u->tahapan_count > 0 || ! $u->tipeRumah) {
                continue;
            }

            $perTipe[$u->tipe_rumah_id] ??= $this->bobot->isi($u->tipeRumah);
            $urut = 0;

            foreach ($perTipe[$u->tipe_rumah_id] as $gi => $g) {
                foreach ($g['items'] as $i) {
                    $u->tahapan()->create([
                        'kode_grup' => $g['kode'],
                        'nama_grup' => $g['nama'],
                        'urutan_grup' => $gi,
                        'nama' => $i['nama'],
                        'bobot' => $i['bobot'],
                        'minggu_ke' => $i['minggu_ke'],
                        'durasi_minggu' => $i['durasi_minggu'],
                        'pecahan' => $i['pecahan'],
                        'urutan' => $urut++,
                    ]);
                }
            }
        }
    }

    /**
     * Jadwal kurva-S rencana (meniru SpkJadwal::pastikan Delta): bobot tiap pekerjaan
     * dari unit pertama (dinormalkan ke total 100) disebar rata sepanjang durasinya,
     * dijangkarkan ke tanggal mulai SPK, lalu dijumlah kumulatif dengan batas 100.
     */
    public function bangunJadwal(Spk $spk): void
    {
        $tahapan = $spk->units()->with('tahapan')->orderBy('id')->first()?->tahapan ?? collect();
        $total = (float) $tahapan->sum('bobot');

        $spk->jadwal()->delete();

        if ($total <= 0 || ! $spk->tanggal_mulai) {
            return;
        }

        $kontribusi = [];
        $mingguTerakhir = 1;

        foreach ($tahapan as $t) {
            $mulai = max(1, (int) $t->minggu_ke);
            $durasi = max(1, (int) $t->durasi_minggu);
            $perMinggu = (float) $t->bobot / $total * 100 / $durasi;

            for ($w = $mulai; $w < $mulai + $durasi; $w++) {
                $kontribusi[$w] = ($kontribusi[$w] ?? 0) + $perMinggu;
                $mingguTerakhir = max($mingguTerakhir, $w);
            }
        }

        $awal = CarbonImmutable::parse($spk->tanggal_mulai)->startOfDay();
        $kumulatif = 0;

        for ($w = 1; $w <= $mingguTerakhir; $w++) {
            $kumulatif += $kontribusi[$w] ?? 0;
            $mulaiMinggu = $awal->addWeeks($w - 1);

            $spk->jadwal()->create([
                'minggu_ke' => $w,
                'tanggal_mulai' => $mulaiMinggu,
                'tanggal_selesai' => $mulaiMinggu->addDays(6),
                'rencana_kumulatif' => round(min(100, $kumulatif), 2),
            ]);
        }
    }

    private function tolakBilaBermasalah(Spk $spk): void
    {
        $masalah = $this->periksa($spk);

        if ($masalah !== []) {
            throw ValidationException::withMessages(['spk' => $masalah]);
        }
    }
}
