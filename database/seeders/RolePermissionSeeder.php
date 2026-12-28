<?php

namespace Database\Seeders;

use App\Support\Notifikasi;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Seluruh izin yang dikenal sistem pusat (guard `web`).
     *
     * DBOS (guard `sales`) tidak pakai Spatie — pakai middleware sendiri.
     *
     * Dibuka sebagai method statis supaya perintah izin:lengkapi memakai daftar
     * yang sama persis — satu sumber, bukan dua salinan yang bisa berbeda.
     *
     * @return list<string>
     */
    public static function daftarIzin(): array
    {
        return [
            // ─── SISTEM ───
            'user.kelola',        // Kelola user & role
            'ttd.kelola',         // Register / update tanda tangan sendiri

            // ─── MASTER (breakdown per entitas) ───
            'master.kelola',          // Umbrella: kelola SEMUA master (backward compat + super-admin)
            'master.perusahaan.kelola',
            'master.proyek.kelola',
            'master.tipe.kelola',     // PM: buka blok baru, atur harga tipe
            'master.rumah.kelola',    // PM: kelola unit rumah (blok+nomor)
            'master.customer.kelola',
            'master.sales.kelola',
            'master.bankkpr.kelola',
            'master.notaris.kelola',
            'master.subcon.kelola',
            'master.supplier.kelola', // Supplier barang untuk Modul Pembelian
            'master.va.kelola',       // Virtual account
            'master.coa.kelola',      // Chart of Accounts

            // ─── SPR (breakdown per aksi) ───
            'spr.lihat',          // Lihat list & detail SPR + halaman pembatalan
            'spr.approve',        // Approve SPR sebagai Project Manager
            'spr.batal',          // Proses pembatalan SPR + refund
            'spr.pindah-unit',    // Pindah kavling / swap SPR
            'spr.cetak',          // Cetak PDF SPR final
            'spr.akad',           // Tandai SPR sudah akad + isi tanggalnya.
            // Sementara di Admin Sales; pindah ke Admin KPR
            // begitu modul Rencana Akad dipakai.
            'promo.kelola',        // Kelola Promo Penjualan + lampirkan promo susulan ke SPR — Admin Sales
            'biayatambahan.kelola', // Input realisasi biaya tambahan unit + refund (Finance & Admin Sales)
            'pemberkasan.kelola',  // Input tahapan pemberkasan KPR (BM, WCR, SP3K, LPA, Rencana Akad) — Admin KPR
            'pemberkasan.lihat',   // View-only pemberkasan (direktur, PM, finance)
            'rencanaakad.kelola',    // Susun rencana akad, lampirkan unit, ajukan — Admin KPR
            'rencanaakad.mengetahui', // Setujui pengajuan sebagai "Diketahui" — Project Manager
            'rencanaakad.approve',   // Setujui final & kunci tanggal fix — Direktur
            'rencanaakad.lihat',     // View-only rencana akad (finance)
            'matrix.kelola',       // Unggah berkas Matrix — sengaja hanya super-admin
            'matrix.lihat',        // Lihat Laporan Mikro / Makro / Non Lot

            // ─── LEGAL / PERIZINAN (pecah sertifikat) ───
            'legal.pengajuan.kelola',   // Ajukan pecah sertifikat ke BPN
            'legal.sertifikat.kelola',  // Catat sertifikat terbit + unggah scannya
            'legal.serahterima.kelola', // Serahkan sertifikat ke bank + unggah BAST
            'legal.lihat',              // Lihat arsip & status sertifikat (view-only)

            // ─── TEKNIK (progres fisik bangunan) ───
            'teknik.rumah.lihat',   // Lihat menu teknik/rumah (Admin Teknik, PM, Direktur)
            'teknik.rumah.update',  // Update progres fisik + LOT (Admin Teknik only)
            'teknik.bobot.kelola',  // Bobot pekerjaan per tipe rumah + harga borongan (dasar progres & kurva-S)
            'teknik.spk.lihat',     // Lihat daftar & detail SPK pembangunan
            'teknik.spk.kelola',    // Buat, ubah, ajukan permintaan SPK (Admin Teknik)
            'teknik.spk.setujui',   // Setujui (terbitkan) atau tolak permintaan SPK

            // ─── TARGET MARKETING (RAB tahunan direksi) ───
            'target.kelola',        // Input/edit target akad & penjualan per proyek per tahun

            // ─── FINANCE ───
            'pembayaran.kelola',  // Konfirmasi UTJ + realisasi cicilan + tempel materai
            'pembayaran.approve', // Approve refund / reversal (biasanya finance-manager)
            'utj.verifikasi',     // Verifikasi booking fee (UTJ) sehingga SPR disetujui — FAT

            // ─── PEMBELIAN (PR → review FAT → [direktur bila di atas batas] → PO → bayar → barang datang) ───
            'pembelian.minta',     // Buat & ajukan permintaan pembelian (PR) — admin tiap departemen
            'pembelian.review',    // Review PR sebagai Keuangan (FAT): setujui / kembalikan / tolak
            'pembelian.anggaran',  // Setujui PR di atas batas persetujuan FAT — bawaan Direktur
            'pembelian.po',        // Terbitkan, batalkan & cetak PO — Keuangan
            'pembelian.bayar',     // Catat pembayaran ke supplier — Keuangan
            'pembelian.terima',    // Catat barang datang — Keuangan / Admin Teknik
            'pembelian.lihat',     // Lihat semua PR & PO (view-only)

            // ─── AKUNTING ───
            'jurnal.umum.kelola',      // Input/edit jurnal umum (draft)
            'jurnal.bank.kelola',      // Input/edit jurnal bank
            'jurnal.kaskecil.kelola',  // Input/edit jurnal kas kecil
            'jurnal.post',             // Posting jurnal (draft → posted), biasanya manager
            'jurnal.delete',           // Hapus jurnal, biasanya manager
            'bukubesar.lihat',         // Lihat buku besar
            'kasbank.lihat',           // Lihat dashboard Kas & Bank
            'labarugi.lihat',          // Lihat laporan laba rugi
            'neraca.lihat',            // Lihat neraca
            'neracasaldo.lihat',       // Lihat neraca saldo (trial balance)
            'neracalajur.lihat',       // Lihat neraca lajur (worksheet 10 kolom)
            'aruskas.lihat',           // Lihat arus kas (cash flow statement)
            'aktivatetap.kelola',      // CRUD aktiva tetap
            'aktivatetap.lihat',       // Lihat aktiva tetap

            // ─── LAPORAN ───
            'laporan.lihat',

            // ─── LOG & MONITORING ───
            'log.lihat',
            'monitoring.lihat',    // Feed monitoring realtime + notifikasi (PM, Direktur)
            'notifikasi.keuangan', // Bell notif khusus event Keuangan

            // ─── MODE LIHAT ───
            'lihat.semua',         // Buka halaman daftar (Master, Jurnal Umum, Penerimaan, Promo, Target) tanpa bisa mengubah — Advisor
        ];
    }

    /**
     * Izin yang seharusnya dimiliki tiap role.
     *
     * @return array<string, list<string>>
     */
    public static function matriksRole(): array
    {
        $matriks = [
            // Super admin: SEMUA permission
            'super-admin' => self::daftarIzin(),

            // Direktur: view-only (SPR, akunting, laporan, log, monitor) + kelola target
            'direktur' => [
                'matrix.lihat',
                'pembelian.anggaran',
                'pembelian.lihat',
                'rencanaakad.approve',
                'rencanaakad.lihat',
                'target.kelola',
                'teknik.spk.lihat',
                'spr.lihat',
                'spr.cetak',
                'pemberkasan.lihat',
                'legal.lihat',
                'teknik.rumah.lihat',
                'bukubesar.lihat',
                'kasbank.lihat',
                'labarugi.lihat',
                'neraca.lihat',
                'neracasaldo.lihat',
                'neracalajur.lihat',
                'aruskas.lihat',
                'aktivatetap.lihat',
                'laporan.lihat',
                'log.lihat',
                'monitoring.lihat',
                'ttd.kelola',
            ],

            // Project Manager: approve SPR + kelola master proyek/tipe/rumah (untuk buka blok)
            'project-manager' => [
                'matrix.lihat',
                'pembelian.minta',
                'pembelian.lihat',
                'master.subcon.kelola',
                'rencanaakad.mengetahui',
                'rencanaakad.lihat',
                'master.proyek.kelola',
                'master.tipe.kelola',
                'master.rumah.kelola',
                'spr.lihat',
                'spr.approve',
                'spr.pindah-unit',
                'spr.cetak',
                'pemberkasan.lihat',
                'legal.lihat',
                'teknik.rumah.lihat',
                'teknik.spk.lihat',
                // teknik.spk.setujui (PM penyetuju SPK, keputusan 30 Nov 2026) belum dipasang: alur
                // permintaan SPK menunggu contoh SPK dari Teknik. SPK berjalan datang dari Excel (10 Des 2026).
                'laporan.lihat',
                'log.lihat',
                'monitoring.lihat',
                'ttd.kelola',
            ],

            // Finance: full akunting + pembayaran + master keuangan (notaris/VA/COA)
            'finance' => [
                'matrix.lihat',
                'master.subcon.kelola',
                'master.supplier.kelola',
                'pembelian.minta',
                'pembelian.review',
                'pembelian.po',
                'pembelian.bayar',
                'pembelian.terima',
                'pembelian.lihat',
                'rencanaakad.lihat',
                'master.bankkpr.kelola',
                'master.notaris.kelola',
                'master.va.kelola',
                'master.coa.kelola',
                'spr.lihat',
                'spr.cetak',
                'pembayaran.kelola',
                'pembayaran.approve',
                'utj.verifikasi',
                'pemberkasan.lihat',
                'legal.lihat',
                'biayatambahan.kelola',
                'jurnal.umum.kelola',
                'jurnal.bank.kelola',
                'jurnal.kaskecil.kelola',
                'jurnal.post',
                'jurnal.delete',
                'bukubesar.lihat',
                'kasbank.lihat',
                'labarugi.lihat',
                'neraca.lihat',
                'neracasaldo.lihat',
                'neracalajur.lihat',
                'aruskas.lihat',
                'aktivatetap.kelola',
                'aktivatetap.lihat',
                'laporan.lihat',
                'notifikasi.keuangan',
                'ttd.kelola',
            ],

            // Admin KPR: kelola customer + proses pembatalan SPR + pemberkasan KPR + laporan
            'admin-kpr' => [
                'matrix.lihat',
                'pembelian.minta',
                'rencanaakad.kelola',
                'rencanaakad.lihat',
                // Tarif biaya proses akad datang dari bank dan berubah dari
                // waktu ke waktu — Admin KPR yang pertama tahu, jadi ia yang
                // memperbaruinya, bukan menunggu giliran orang lain.
                'master.bankkpr.kelola',
                'master.customer.kelola',
                'spr.lihat',
                'spr.batal',
                'spr.cetak',
                'pemberkasan.kelola',
                'legal.lihat',
                'laporan.lihat',
                'ttd.kelola',
            ],

            // Admin Sales: kelola realisasi biaya tambahan unit + lihat SPR
            'admin-sales' => [
                'matrix.lihat',
                'pembelian.minta',
                'promo.kelola',
                'spr.akad',
                'spr.lihat',
                'spr.cetak',
                'biayatambahan.kelola',
                'laporan.lihat',
                'ttd.kelola',
            ],

            // Admin Teknik: input progres fisik + LOT rumah (tanpa akses harga/finansial)
            'admin-teknik' => [
                'teknik.rumah.lihat',
                'pembelian.minta',
                'pembelian.terima',
                'teknik.rumah.update',
                'teknik.spk.lihat',
                // teknik.bobot.kelola & teknik.spk.kelola menyusul bersama alur permintaan SPK.
            ],

            // Admin Legal: pecah sertifikat sampai diserahkan ke bank.
            // Izin serah terima sengaja terpisah — kalau nanti diputuskan
            // Marketing yang menyerahkan, tinggal dipindah tanpa mengubah kode.
            'admin-legal' => [
                'legal.pengajuan.kelola',
                'pembelian.minta',
                'legal.sertifikat.kelola',
                'legal.serahterima.kelola',
                'legal.lihat',
                'laporan.lihat',
                'ttd.kelola',
            ],
        ];

        // Staf Keuangan menyiapkan transaksi, FAT yang mengesahkan: posting jurnal dan verifikasi
        // UTJ tetap di tangan FAT (diputuskan 9 Nov 2026), begitu juga persetujuan PR — untuk
        // sementara hanya Bu Uli (10 Nov 2026). Diturunkan dari finance supaya izin keuangan yang
        // ditambah kemudian ikut terbawa.
        $matriks['staf-keuangan'] = array_values(array_diff($matriks['finance'], ['jurnal.post', 'utj.verifikasi', 'pembelian.review']));

        // Advisor (28 Des 2026): melihat semua seperti admin, tanpa User Akses/Notifikasi dan tanpa
        // bisa mengubah apa pun. Diturunkan dari daftar izin supaya izin "lihat" baru ikut terbawa.
        $matriks['advisor'] = array_values(array_filter(
            self::daftarIzin(),
            fn (string $izin) => str_ends_with($izin, '.lihat') || in_array($izin, ['lihat.semua', 'spr.cetak'], true),
        ));

        return $matriks;
    }

    /**
     * Tegakkan matriks izin persis seperti di kode.
     *
     * Memakai syncPermissions, jadi izin yang diberikan manual di luar matriks
     * ini akan dicabut. Untuk lingkungan berjalan yang isinya sudah disesuaikan
     * tangan, pakai `php artisan izin:lengkapi` — ia hanya menambahkan.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissions = self::daftarIzin();

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $roleMatrix = self::matriksRole();

        // Hapus role lama yang sudah tidak dipakai di web (sales-* di DBOS guard sendiri).
        Role::whereIn('name', ['sales-lapangan', 'sales-admin', 'fat'])
            ->where('guard_name', 'web')
            ->delete();

        // Hapus permission yang tidak dipakai lagi (legacy dari seeder awal).
        Permission::whereIn('name', [
            'customer.kelola', 'dbos.kelola', 'spr.kelola', 'approval.proses',
            'jurnal.kelola', 'kpr.kelola', 'sp3k.kelola', 'akad.kelola',
            'utj.konfirmasi',
            'bukubank.lihat', // halaman Buku Bank sudah dihapus (dilebur ke Buku Besar)
        ])
            ->where('guard_name', 'web')
            ->delete();

        foreach ($roleMatrix as $roleName => $rolePermissions) {
            $role = Role::findOrCreate($roleName, 'web');
            $role->syncPermissions($rolePermissions);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Isi awal Pengaturan Notifikasi (lonceng + HP) — hanya bila belum ada aturan sama sekali.
        Notifikasi::isiAturanAwal();
    }
}
