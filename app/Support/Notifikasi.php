<?php

namespace App\Support;

use App\Models\Master\Perusahaan;
use App\Models\NotifikasiAturan;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Pengaturan Notifikasi (22 Des 2026) — kejadian apa sampai ke siapa.
 *
 * Satu aturan berlaku untuk lonceng dan HP sekaligus: peran yang dicentang untuk
 * suatu kejadian melihatnya di lonceng, dan HP penggunanya ikut berbunyi — kecuali
 * notifikasi HP sedang dimatikan atau jam tenang.
 */
final class Notifikasi
{
    /** Kelompok kejadian di halaman pengaturan, berurutan. */
    public const KELOMPOK = [
        'penjualan' => 'Penjualan',
        'keuangan' => 'Keuangan',
        'unit' => 'Unit',
        'kpr' => 'Pemberkasan & Akad',
        'legal' => 'Legal',
        'pembelian' => 'Pembelian',
        'akunting' => 'Akunting',
        'tipe_rumah' => 'Tipe Rumah',
        'akses' => 'User & Akses',
        'lainnya' => 'Lainnya',
    ];

    /** Awalan kode kejadian → kelompoknya (sama dengan kategori log di BusinessActivityLogger). */
    private const AWALAN = [
        'booking' => 'penjualan', 'spr' => 'penjualan', 'konsumen' => 'penjualan',
        'utj' => 'keuangan', 'realisasi' => 'keuangan', 'refund' => 'keuangan',
        'materai' => 'keuangan', 'biaya_tambahan' => 'keuangan',
        'unit' => 'unit',
        'pemberkasan' => 'kpr', 'rencana_akad' => 'kpr',
        'sertifikat' => 'legal', 'legal' => 'legal',
        'pr' => 'pembelian', 'po' => 'pembelian', 'supplier' => 'pembelian', 'pengaturan_pembelian' => 'pembelian',
        'jurnal' => 'akunting',
        'tipe' => 'tipe_rumah',
        'user' => 'akses', 'peran' => 'akses', 'izin' => 'akses', 'notifikasi' => 'akses',
    ];

    /** Kunci ingatan per permintaan: kejadian per susunan peran. */
    private const INGATAN = 'notifikasi.kejadian';

    /**
     * Semua kejadian yang bisa dikirim, per kelompok.
     *
     * @return array<string, array<string, string>> kelompok => [kode => nama]
     */
    /** Kejadian yang sudah tidak dicatat lagi; labelnya tetap ada untuk riwayat, tapi tidak ditawarkan sebagai notifikasi. */
    private const TIDAK_DICATAT_LAGI = ['spr.approved'];

    public static function katalog(): array
    {
        $hasil = array_fill_keys(array_keys(self::KELOMPOK), []);

        foreach (array_diff_key(BusinessActivityLogger::EVENT_LABELS, array_flip(self::TIDAK_DICATAT_LAGI)) as $kode => $nama) {
            $hasil[self::kelompok($kode)][$kode] = $nama;
        }

        return array_filter($hasil);
    }

    public static function kelompok(string $kode): string
    {
        return self::AWALAN[strstr($kode, '.', true) ?: $kode] ?? 'lainnya';
    }

    /** @return list<string> kode kejadian yang diterima user lewat perannya */
    public static function kejadianUntuk(?User $user): array
    {
        if (! $user) {
            return [];
        }

        $peran = $user->roles->pluck('id')->sort()->values();
        $kunci = $peran->implode(',');
        // Lonceng ditanya beberapa kali dalam satu halaman; diingat sepanjang permintaan saja.
        $ingatan = request()->attributes->get(self::INGATAN, []);

        if (! array_key_exists($kunci, $ingatan)) {
            $ingatan[$kunci] = $peran->isEmpty() ? [] : NotifikasiAturan::query()
                ->whereIn('role_id', $peran)
                ->distinct()
                ->orderBy('event')
                ->pluck('event')
                ->all();
            request()->attributes->set(self::INGATAN, $ingatan);
        }

        return $ingatan[$kunci];
    }

    public static function punyaLonceng(?User $user): bool
    {
        return self::kejadianUntuk($user) !== [];
    }

    /** @return list<int> user aktif yang perannya menerima kejadian ini */
    public static function penerima(string $kode): array
    {
        $peran = NotifikasiAturan::where('event', $kode)->pluck('role_id');

        if ($peran->isEmpty()) {
            return [];
        }

        return User::query()
            ->where('is_aktif', true)
            ->whereHas('roles', fn ($q) => $q->whereIn(config('permission.table_names.roles', 'roles').'.id', $peran))
            ->pluck('id')
            ->all();
    }

    /** Dipanggil setiap kali aturan berubah. */
    public static function lupakan(): void
    {
        request()->attributes->remove(self::INGATAN);
    }

    /**
     * Jam tenang boleh melewati tengah malam (21.00–07.00). Mulai = selesai atau
     * salah satunya kosong berarti tidak ada jam tenang.
     */
    public static function sedangJamTenang(?Perusahaan $setelan, ?CarbonInterface $waktu = null): bool
    {
        $mulai = substr((string) $setelan?->notif_jam_tenang_mulai, 0, 5);
        $selesai = substr((string) $setelan?->notif_jam_tenang_selesai, 0, 5);

        if ($mulai === '' || $selesai === '' || $mulai === $selesai) {
            return false;
        }

        $kini = ($waktu ?? now())->format('H:i');

        return $mulai < $selesai
            ? $kini >= $mulai && $kini < $selesai
            : $kini >= $mulai || $kini < $selesai;
    }

    /** Nama perangkat yang mudah dikenali dari user agent: "Android · Chrome", "iPhone". */
    public static function namaPerangkat(?string $ua): ?string
    {
        if (! $ua) {
            return null;
        }

        $sistem = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Perangkat lain',
        };

        $peramban = match (true) {
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Edg') => 'Edge',
            str_contains($ua, 'OPR/') => 'Opera',
            str_contains($ua, 'Firefox/'), str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'CriOS'), str_contains($ua, 'Chrome/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => null,
        };

        return $peramban ? $sistem.' · '.$peramban : $sistem;
    }

    /**
     * Isi awal aturan, meniru lonceng sebelum ada pengaturan: izin monitoring.lihat
     * menerima semua kejadian penjualan, keuangan, dan unit; izin notifikasi.keuangan
     * menerima SPR diajukan dan konsumen tanda tangan. Tidak berbuat apa-apa bila
     * aturan sudah ada, supaya pilihan Super Admin tidak tertimpa seeder.
     */
    public static function isiAturanAwal(): void
    {
        $tabel = config('permission.table_names');

        if (DB::table('notifikasi_aturan')->exists()) {
            return;
        }

        $katalog = self::katalog();
        $semua = array_merge(...array_map(fn ($k) => array_keys($katalog[$k] ?? []), ['penjualan', 'keuangan', 'unit']));
        $menurutIzin = [
            'monitoring.lihat' => $semua,
            'notifikasi.keuangan' => ['spr.submitted', 'konsumen.signed'],
            // PM perlu tahu ada SPR baru yang menunggu persetujuannya, walau tanpa akses Monitoring.
            'spr.approve' => ['spr.menunggu_pm'],
        ];

        $izinPeran = DB::table($tabel['role_has_permissions'])
            ->join($tabel['permissions'], $tabel['permissions'].'.id', '=', $tabel['role_has_permissions'].'.permission_id')
            ->whereIn($tabel['permissions'].'.name', array_keys($menurutIzin))
            ->get([$tabel['role_has_permissions'].'.role_id', $tabel['permissions'].'.name']);

        $baris = [];
        foreach ($izinPeran as $x) {
            foreach ($menurutIzin[$x->name] as $kode) {
                $baris[$x->role_id.'|'.$kode] = ['role_id' => $x->role_id, 'event' => $kode, 'created_at' => now(), 'updated_at' => now()];
            }
        }

        foreach (array_chunk(array_values($baris), 200) as $potong) {
            DB::table('notifikasi_aturan')->insert($potong);
        }

        self::lupakan();
    }
}
