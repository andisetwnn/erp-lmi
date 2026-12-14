<?php

namespace App\Support;

/**
 * Tahap checklist pengawas untuk satu item pekerjaan (meniru ProgresConfig Opname Teknik Delta).
 *
 * Pecahan bernama (≥ 2 langkah, mis. dari PDF "Penyesuaian Bobot") selalu menang — itu
 * ditetapkan manusia. Bila tidak ada, jumlah tahap ditentukan dari skor = bobot × durasi
 * minggu, supaya pekerjaan lama-tapi-bobot-kecil tetap punya titik periksa di tengah:
 *
 *   skor > 15 → 4 tahap (25/50/75/100)
 *   skor >  3 → 2 tahap (50/100)
 *   sisanya   → 1 tahap (sekali centang)
 */
class TahapProgres
{
    public const AMBANG_4 = 15.0;

    public const AMBANG_2 = 3.0;

    /**
     * @param  array<int, mixed>|null  $pecahan  [{persen, nama}]
     * @return list<array{persen: int, nama: string}>
     */
    public static function untuk(float $bobot, int $durasi, ?array $pecahan = null): array
    {
        $langkah = collect($pecahan ?? [])
            ->filter(fn ($p) => is_array($p) && (int) ($p['persen'] ?? 0) > 0)
            ->map(fn ($p) => ['persen' => min(100, (int) $p['persen']), 'nama' => trim((string) ($p['nama'] ?? ''))])
            ->sortBy('persen')
            ->unique('persen')
            ->values()
            ->all();

        if (count($langkah) >= 2) {
            if ($langkah[array_key_last($langkah)]['persen'] !== 100) {
                $langkah[] = ['persen' => 100, 'nama' => 'Selesai'];
            }

            return $langkah;
        }

        $skor = $bobot * max(1, $durasi);
        $persen = $skor > self::AMBANG_4 ? [25, 50, 75, 100] : ($skor > self::AMBANG_2 ? [50, 100] : [100]);

        return array_map(fn (int $p) => ['persen' => $p, 'nama' => $p.'%'], $persen);
    }
}
