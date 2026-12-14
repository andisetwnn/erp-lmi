<?php

namespace App\Services;

use App\Models\Master\TipeRumah;
use App\Models\Teknik\BobotPekerjaanGrup;
use App\Models\Teknik\BobotPekerjaanVersi;
use Illuminate\Support\Facades\DB;

/**
 * Bobot pekerjaan per tipe rumah (meniru template bobot Opname Teknik Delta).
 *
 * Bobot selalu disimpan utuh per tipe — seluruh grup & item diganti — lalu dicatat
 * sebagai versi, supaya perubahan bisa ditelusuri dan dipulihkan. SPK yang sudah
 * terbit memakai salinannya sendiri, jadi perubahan di sini tidak menggeser SPK berjalan.
 */
class BobotPekerjaanService
{
    /** Jumlah versi yang disimpan per tipe; yang lebih lama dibuang. */
    public const BATAS_VERSI = 30;

    public function __construct(private TimeScheduleParser $parser) {}

    /**
     * Isi bobot satu tipe dalam bentuk larik (untuk layar, versi, dan salinan SPK).
     *
     * @return list<array{kode: ?string, nama: string, items: list<array{nama: string, bobot: float, minggu_ke: int, durasi_minggu: int, pecahan: ?array}>}>
     */
    public function isi(TipeRumah $tipe): array
    {
        return $tipe->bobotGrup()->with('items')->get()->map(fn (BobotPekerjaanGrup $g) => [
            'kode' => $g->kode,
            'nama' => $g->nama,
            'items' => $g->items->map(fn ($i) => [
                'nama' => $i->nama,
                'bobot' => (float) $i->bobot,
                'minggu_ke' => (int) $i->minggu_ke,
                'durasi_minggu' => (int) $i->durasi_minggu,
                'pecahan' => $i->pecahan,
            ])->values()->all(),
        ])->values()->all();
    }

    /** @param  list<array<string, mixed>>  $grup */
    public static function total(array $grup): float
    {
        return round(collect($grup)->sum(fn ($g) => collect($g['items'] ?? [])->sum(fn ($i) => (float) ($i['bobot'] ?? 0))), 4);
    }

    /**
     * Ganti seluruh bobot tipe dengan isi baru, lalu catat versinya.
     *
     * @param  list<array<string, mixed>>  $grup
     */
    public function simpan(TipeRumah $tipe, array $grup, string $label, ?int $userId): void
    {
        DB::transaction(function () use ($tipe, $grup, $label, $userId) {
            TipeRumah::whereKey($tipe->id)->lockForUpdate()->first();
            $tipe->bobotGrup()->delete();

            foreach (array_values($grup) as $gi => $g) {
                $baru = $tipe->bobotGrup()->create([
                    'kode' => filled($g['kode'] ?? null) ? trim($g['kode']) : null,
                    'nama' => trim((string) $g['nama']),
                    'urutan' => $gi,
                ]);

                foreach (array_values($g['items'] ?? []) as $ii => $i) {
                    $baru->items()->create([
                        'nama' => trim((string) $i['nama']),
                        'bobot' => round((float) $i['bobot'], 4),
                        'minggu_ke' => max(1, (int) ($i['minggu_ke'] ?? 1)),
                        'durasi_minggu' => max(1, (int) ($i['durasi_minggu'] ?? 1)),
                        'pecahan' => ! empty($i['pecahan']) ? array_values($i['pecahan']) : null,
                        'urutan' => $ii,
                    ]);
                }
            }

            $this->catatVersi($tipe, $label, $userId);
        });
    }

    public function catatVersi(TipeRumah $tipe, string $label, ?int $userId): BobotPekerjaanVersi
    {
        $isi = $this->isi($tipe);

        $versi = BobotPekerjaanVersi::create([
            'tipe_rumah_id' => $tipe->id,
            'user_id' => $userId,
            'label' => $label,
            'total' => self::total($isi),
            'isi' => $isi,
        ]);

        $simpan = BobotPekerjaanVersi::where('tipe_rumah_id', $tipe->id)->latest('id')->limit(self::BATAS_VERSI)->pluck('id');
        BobotPekerjaanVersi::where('tipe_rumah_id', $tipe->id)->whereNotIn('id', $simpan)->delete();

        return $versi;
    }

    public function pulihkan(BobotPekerjaanVersi $versi, ?int $userId): void
    {
        $tipe = $versi->tipeRumah;
        $this->simpan($tipe, $versi->isi, 'Pulihkan versi '.$versi->created_at->format('d/m/Y H:i'), $userId);
    }

    public function salinDari(TipeRumah $sumber, TipeRumah $tujuan, ?int $userId): void
    {
        $this->simpan($tujuan, $this->isi($sumber), 'Salin dari '.$sumber->tipe, $userId);
    }

    /**
     * Ganti bobot tipe dengan isi sheet TIME SCHEDULE dari Excel.
     *
     * @return float total bobot hasil impor
     */
    public function imporTimeSchedule(TipeRumah $tipe, string $path, ?int $userId): float
    {
        $hasil = $this->parser->baca($path);
        $this->simpan($tipe, $hasil['grup'], 'Impor Time Schedule', $userId);

        return $hasil['total'];
    }
}
