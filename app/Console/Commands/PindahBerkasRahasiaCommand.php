<?php

namespace App\Console\Commands;

use App\Support\BerkasRahasia;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Memindahkan berkas rahasia dari disk publik ke disk privat (audit keamanan K2/T1, 27 Des 2026).
 *
 * Setiap berkas yang dirujuk database disalin ke disk privat dengan nama acak (sebagian KTP
 * dulu bernama NIK), semua kolom yang merujuk alamat lama diganti sekaligus dalam satu
 * transaksi, lalu berkas publiknya dihapus setelah salinannya terbukti sama. Berkas di folder
 * rahasia yang tidak dirujuk siapa pun diarsipkan ke disk privat (tidak bisa dibuka lewat web).
 *
 * Tanpa --jalankan hanya menghitung. Aman diulang: berkas yang sudah pindah dilewati.
 */
class PindahBerkasRahasiaCommand extends Command
{
    protected $signature = 'berkas:pindah-privat {--jalankan : Benar-benar memindahkan berkas dan mengubah database}';

    protected $description = 'Pindahkan KTP, tanda tangan, bukti transfer, dan SPR bermeterai dari disk publik ke disk privat';

    /** Kolom yang menyimpan alamat berkas rahasia. */
    public const KOLOM = [
        'prospect_customer' => ['foto_ktp'],
        'customer' => ['foto_ktp'],
        'users' => ['tanda_tangan_path'],
        'sales' => ['tanda_tangan_path'],
        'spr' => ['utj_bukti_path', 'ttd_sales_path', 'ttd_finance_path', 'ttd_pm_path', 'konsumen_ttd_path', 'dokumen_signed_path', 'materai_file_path'],
        'rencana_akad' => ['direksi_ttd_path'],
    ];

    /** Folder publik yang isinya rahasia. `customer` = PDF KTP sumber impor yang tidak dirujuk. */
    private const FOLDER_PUBLIK = [...BerkasRahasia::FOLDER, 'customer', 'livewire-tmp'];

    public function handle(): int
    {
        $jalankan = (bool) $this->option('jalankan');
        $publik = Storage::disk('public');
        $privat = BerkasRahasia::disk();

        // 1. Semua alamat yang dirujuk database.
        $dirujuk = collect(self::KOLOM)
            ->flatMap(fn ($kolom, $tabel) => collect($kolom)->flatMap(fn ($k) => DB::table($tabel)->whereNotNull($k)->where($k, '!=', '')->pluck($k)))
            ->unique()->values();

        $peta = [];
        $sudahPrivat = 0;
        $hilang = [];
        foreach ($dirujuk as $lama) {
            if ($privat->exists($lama)) {
                $sudahPrivat++;

                continue;
            }
            if (! $publik->exists($lama)) {
                $hilang[] = $lama;

                continue;
            }
            $folder = trim(dirname($lama), '.');
            $ekstensi = pathinfo($lama, PATHINFO_EXTENSION);
            $peta[$lama] = ($folder !== '' ? $folder.'/' : '').Str::random(40).($ekstensi !== '' ? '.'.$ekstensi : '');
        }

        // 2. Berkas di folder rahasia yang tidak dirujuk siapa pun → arsip privat.
        $yatim = collect(self::FOLDER_PUBLIK)
            ->flatMap(fn ($f) => $publik->allFiles($f))
            ->reject(fn ($p) => $dirujuk->contains($p) || str_ends_with($p, '.gitignore'))
            ->values();

        $this->info(($jalankan ? 'MENJALANKAN' : 'SIMULASI').' — dirujuk database: '.$dirujuk->count()
            .', akan dipindah: '.count($peta).', sudah privat: '.$sudahPrivat
            .', tidak ada berkasnya: '.count($hilang).', tak dirujuk (diarsipkan): '.$yatim->count());

        foreach ($hilang as $p) {
            $this->line("  berkas tidak ada: {$p}");
        }

        if (! $jalankan) {
            return self::SUCCESS;
        }

        // 3. Salin + cocokkan isi sebelum database diubah.
        foreach ($peta as $lama => $baru) {
            $isi = $publik->get($lama);
            $privat->put($baru, $isi);
            if (hash('sha256', (string) $privat->get($baru)) !== hash('sha256', (string) $isi)) {
                $this->error("Salinan tidak sama: {$lama} — berhenti, database belum diubah.");

                return self::FAILURE;
            }
        }

        // 4. Ganti semua rujukan sekaligus.
        $diubah = DB::transaction(function () use ($peta) {
            $jumlah = 0;
            foreach (self::KOLOM as $tabel => $kolom) {
                foreach ($kolom as $k) {
                    foreach ($peta as $lama => $baru) {
                        $jumlah += DB::table($tabel)->where($k, $lama)->update([$k => $baru]);
                    }
                }
            }

            return $jumlah;
        });

        // 5. Baru sekarang berkas publik dihapus.
        foreach (array_keys($peta) as $lama) {
            $publik->delete($lama);
        }

        foreach ($yatim as $p) {
            $tujuan = 'arsip-publik-lama/'.$p;
            $privat->put($tujuan, $publik->get($p));
            if ($privat->size($tujuan) === $publik->size($p)) {
                $publik->delete($p);
            }
        }

        $this->info("Selesai: {$diubah} rujukan diperbarui, ".count($peta).' berkas dipindah, '.$yatim->count().' berkas diarsipkan.');

        return self::SUCCESS;
    }
}
