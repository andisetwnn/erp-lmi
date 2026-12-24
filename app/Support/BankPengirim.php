<?php

namespace App\Support;

use App\Models\Master\Bank;
use Illuminate\Support\Facades\DB;

/**
 * Bank pengirim konsumen pada realisasi pembayaran (24 Des 2026). Metode yang dipakai
 * di lapangan hanya Bank Transfer; Cash dinonaktifkan dulu dari form, data lama yang
 * tercatat tunai/cash tetap tampil apa adanya.
 */
final class BankPengirim
{
    /** Nilai metode yang boleh dipilih untuk realisasi baru. */
    public const METODE_BARU = 'transfer';

    /** Label metode untuk tampilan; "tunai" (realisasi UM) dan "cash" (biaya tambahan) sama artinya. */
    public const LABEL_METODE = [
        'transfer' => 'Bank Transfer',
        'tunai' => 'Tunai',
        'cash' => 'Cash',
    ];

    /** Bank digital dan dompet digital yang sering dipakai konsumen, ditambahkan ke Master Bank. */
    private const TAMBAHAN = [
        'SeaBank', 'Bank Jago', 'Bank BJB', 'Jenius', 'Bank UOB Indonesia', 'Bank Sinarmas', 'Bank Panin',
        'Bank Muamalat', 'Allo Bank', 'Bank Nobu', 'Superbank', 'blu by BCA Digital',
        'DANA', 'GoPay', 'OVO', 'ShopeePay', 'Flip',
    ];

    /** Bank yang paling sering dipakai konsumen (data prod Des 2026) — jadi tombol di pemilih. */
    private const POPULER = ['BCA', 'MANDIRI', 'BRI', 'BNI', 'BSI', 'SEABANK', 'OCBC'];

    /** Nama pendek yang dipakai orang sehari-hari, bila tidak bisa diturunkan dari nama lengkapnya. */
    private const NAMA_PENDEK = [
        'bank ocbc nisp' => 'OCBC',
        'bank maybank indonesia' => 'Maybank',
        'bank uob indonesia' => 'UOB',
        'blu by bca digital' => 'blu',
    ];

    /** Urutan kelompok di daftar "Lainnya". */
    private const KELOMPOK = ['Bank', 'Bank Digital', 'Dompet Digital'];

    private const BANK_DIGITAL = ['seabank', 'bank jago', 'jago', 'jenius', 'allo bank', 'superbank', 'blu by bca digital', 'bank neo commerce'];

    private const DOMPET_DIGITAL = ['dana', 'gopay', 'ovo', 'shopeepay', 'flip'];

    /**
     * Kata pertama keterangan → nama bank di Master Bank (dicoba berurutan; tanpa
     * membedakan huruf besar-kecil).
     */
    private const DARI_KETERANGAN = [
        'BCA' => ['Bank Central Asia (BCA)', 'BCA'],
        'MANDIRI' => ['Bank Mandiri', 'Mandiri'],
        'BRI' => ['Bank Rakyat Indonesia (BRI)', 'BRI'],
        'BNI' => ['Bank Negara Indonesia (BNI)', 'BNI'],
        'BSI' => ['Bank Syariah Indonesia (BSI)', 'BSI'],
        'BTN' => ['Bank Tabungan Negara (BTN)', 'BTN'],
        'OCBC' => ['Bank OCBC NISP', 'OCBC'],
        'CIMB' => ['Bank CIMB Niaga', 'CIMB'],
        'CIMBNIAGA' => ['Bank CIMB Niaga', 'CIMB'],
        'PERMATA' => ['Bank Permata', 'Permata'],
        'MAYBANK' => ['Bank Maybank Indonesia', 'Maybank'],
        'DANAMON' => ['Bank Danamon', 'Danamon'],
        'MEGA' => ['Bank Mega'],
        'SEABANK' => ['SeaBank'],
        'JAGO' => ['Bank Jago', 'Jago'],
        'BJB' => ['Bank BJB', 'BJB'],
        'JENIUS' => ['Jenius'],
        'UOB' => ['Bank UOB Indonesia', 'UOB'],
        'SINARMAS' => ['Bank Sinarmas', 'Sinarmas'],
        'PANIN' => ['Bank Panin', 'Panin'],
        'MUAMALAT' => ['Bank Muamalat', 'Muamalat'],
        'ALLO' => ['Allo Bank'],
        'ALLOBANK' => ['Allo Bank'],
        'NOBU' => ['Bank Nobu', 'Nobu'],
        'SUPERBANK' => ['Superbank'],
        'BLU' => ['blu by BCA Digital'],
        'DANA' => ['DANA'],
        'GOPAY' => ['GoPay'],
        'OVO' => ['OVO'],
        'SHOPEEPAY' => ['ShopeePay'],
        'FLIP' => ['Flip'],
    ];

    public static function labelMetode(?string $metode, ?string $bank = null): string
    {
        $label = self::LABEL_METODE[$metode ?? ''] ?? ucfirst((string) $metode);

        return $metode === 'transfer' && $bank ? $label.' · '.$bank : $label;
    }

    /** Nama pendek untuk kuitansi, tabel, dan pemilih: "Bank Central Asia (BCA)" → "BCA", "Bank Mandiri" → "Mandiri". */
    public static function singkat(?string $nama): ?string
    {
        if ($nama === null) {
            return null;
        }

        if (isset(self::NAMA_PENDEK[mb_strtolower($nama)])) {
            return self::NAMA_PENDEK[mb_strtolower($nama)];
        }

        if (preg_match('/\(([^)]+)\)/', $nama, $m)) {
            return $m[1];
        }

        return preg_replace('/^Bank\s+/i', '', $nama) ?: $nama;
    }

    /**
     * Isi pemilih bank: bank yang paling sering dipakai konsumen jadi tombol, sisanya
     * dikelompokkan untuk dicari.
     *
     * @return array{populer: list<array{id: string, pendek: string, lengkap: string, kelompok: string}>, semua: list<array{id: string, pendek: string, lengkap: string, kelompok: string}>}
     */
    public static function untukPemilih(): array
    {
        $semua = Bank::query()->orderBy('nama')->get(['id', 'nama'])
            ->map(function (Bank $b) {
                $pendek = self::singkat($b->nama);

                return [
                    'id' => (string) $b->id,
                    'pendek' => $pendek,
                    'lengkap' => $pendek === $b->nama ? '' : $b->nama,
                    'kelompok' => self::kelompok($b->nama),
                ];
            })
            ->sortBy(fn ($b) => [array_search($b['kelompok'], self::KELOMPOK, true), mb_strtolower($b['pendek'])])
            ->values();

        $populer = collect(self::POPULER)
            ->map(function (string $kata) use ($semua) {
                $nama = array_map('mb_strtolower', self::DARI_KETERANGAN[$kata]);

                return $semua->first(fn ($b) => in_array(mb_strtolower($b['lengkap'] ?: $b['pendek']), $nama, true));
            })
            ->filter()
            ->values();

        return ['populer' => $populer->all(), 'semua' => $semua->all()];
    }

    private static function kelompok(string $nama): string
    {
        $nama = mb_strtolower($nama);

        return match (true) {
            in_array($nama, self::DOMPET_DIGITAL, true) => 'Dompet Digital',
            in_array($nama, self::BANK_DIGITAL, true) => 'Bank Digital',
            default => 'Bank',
        };
    }

    public static function lengkapiMaster(): void
    {
        foreach (self::TAMBAHAN as $nama) {
            if (! DB::table('bank')->whereRaw('LOWER(nama) = ?', [mb_strtolower($nama)])->exists()) {
                DB::table('bank')->insert(['nama' => $nama, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    /** Bank dari kata pertama keterangan ("BCA 02/12/26" → BCA), atau null bila tidak jelas. */
    public static function tebakDariKeterangan(?string $keterangan): ?int
    {
        $kata = strtoupper((string) (preg_split('/[^A-Za-z]+/', trim((string) $keterangan), -1, PREG_SPLIT_NO_EMPTY)[0] ?? ''));

        foreach (self::DARI_KETERANGAN[$kata] ?? [] as $nama) {
            $id = DB::table('bank')->whereRaw('LOWER(nama) = ?', [mb_strtolower($nama)])->value('id');
            if ($id) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * Realisasi transfer lama tanpa bank: diisi dari keterangannya bila cocok persis.
     *
     * @return array<string, int> jumlah baris yang terisi per tabel
     */
    public static function isiDariKeterangan(): array
    {
        $terisi = [];

        foreach (['spr_realisasi_pembayaran', 'biaya_tambahan_realisasi'] as $tabel) {
            $terisi[$tabel] = 0;

            DB::table($tabel)->whereNull('bank_id')->where('metode', 'transfer')->whereNotNull('keterangan')
                ->orderBy('id')->get(['id', 'keterangan'])
                ->groupBy(fn ($r) => self::tebakDariKeterangan($r->keterangan) ?? 0)
                ->except(0)
                ->each(function ($baris, $bankId) use ($tabel, &$terisi) {
                    $terisi[$tabel] += DB::table($tabel)->whereIn('id', $baris->pluck('id'))->update(['bank_id' => $bankId]);
                });
        }

        return $terisi;
    }
}
