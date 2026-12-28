<?php

use App\Http\Controllers\BerkasRahasiaController;
use App\Http\Controllers\BukuBesarPdfController;
use App\Http\Controllers\JurnalLampiranController;
use App\Http\Controllers\LaporanAkuntingPdfController;
use App\Http\Controllers\PersetujuanDireksiController;
use App\Http\Controllers\RencanaAkadCetakController;
use App\Models\Master\Perusahaan;
use App\Models\Master\PesananPembelian;
use App\Models\Master\Sales;
use App\Models\Master\Spr;
use App\Models\Master\SprRealisasiPembayaran;
use App\Support\BerkasRahasia;
use App\Support\Panduan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/login')->name('home');

// ============ FITUR #6: Public TTD Konsumen (no auth, akses via hash unik) ============
Route::livewire('spr/sign/{token}', 'pages::public.spr-sign')->name('spr.sign');
Route::livewire('spr/download/{token}', 'pages::public.spr-download')->name('spr.download.page');

// Persetujuan Direksi (magic link universal) — signed URL, tanpa auth.
// URL cukup bawa rencana_id; Direksi (Haryanto/Julianto Boentaran) gambar TTD
// langsung di halaman.
Route::middleware('signed')->group(function () {
    Route::get('persetujuan/rencana-akad/{rencanaId}', [PersetujuanDireksiController::class, 'show'])
        ->name('public.persetujuan-direksi.show')
        ->where('rencanaId', '[0-9]+');
    Route::get('persetujuan/rencana-akad/{rencanaId}/pdf', [PersetujuanDireksiController::class, 'pdf'])
        ->name('public.persetujuan-direksi.pdf')
        ->where('rencanaId', '[0-9]+');
    Route::post('persetujuan/rencana-akad/{rencanaId}', [PersetujuanDireksiController::class, 'setuju'])
        ->name('public.persetujuan-direksi.setuju')
        ->where('rencanaId', '[0-9]+');
});
Route::get('spr/preview/{token}', function (string $token) {
    // Preview dokumen SPR untuk konsumen sebelum tanda tangan.
    // Diakses via link sign yang sama (belum kadaluwarsa & belum di-sign).
    $spr = Spr::with([
        'prospectCustomer.tempatKerja',
        'rumah.tipeRumah',
        'rumah.proyek',
        'rumah.virtualAccount.bank',
        'sales',
        'utjConfirmedBy',
        'pmApprovedBy',
        'terminPembayaran',
    ])->where('konsumen_signing_link_hash', $token)->firstOrFail();

    abort_if(! $spr->konsumen_signing_link_expires_at || $spr->konsumen_signing_link_expires_at->isPast(), 410, 'Link kedaluwarsa.');

    // Gate: NIK wajib sudah diverifikasi di halaman tanda tangan sebelum bisa
    // membuka preview. Tanpa gate ini siapapun yang memegang token bisa
    // membaca dokumen SPR lengkap (nama, NIK, harga, alamat, dsb.).
    abort_unless(session()->get('spr-sign-nik-ok:'.$token) === true, 403, 'Verifikasi NIK dulu di halaman tanda tangan sebelum membuka dokumen.');

    return view('exports.spr-print', ['spr' => $spr, 'isPreview' => true]);
})->name('spr.preview');
Route::get('spr/download/{token}/file', function (string $token) {
    $spr = Spr::where('konsumen_download_link_hash', $token)->firstOrFail();
    abort_if(! $spr->konsumen_download_link_expires_at || $spr->konsumen_download_link_expires_at->isPast(), 410, 'Link kedaluwarsa.');
    abort_if(! $spr->materai_file_path, 404, 'File materai belum tersedia.');

    // Gate: NIK harus sudah diverifikasi di halaman download sebelumnya
    abort_unless(session()->get('spr-dl-nik-ok:'.$token) === true, 403, 'Verifikasi NIK dulu di halaman download.');

    $path = BerkasRahasia::jalur($spr->materai_file_path);
    abort_unless($path, 404, 'File tidak ditemukan.');

    return response()->download($path, 'SPR-'.$spr->nomor_display.'-final.pdf', [
        'Content-Type' => 'application/pdf',
    ]);
})->name('spr.download.file');

// Berkas rahasia (KTP, tanda tangan, bukti transfer, SPR bermeterai) — hanya lewat alamat bertanda
// tangan yang kedaluwarsa, dibuat oleh halaman yang sudah memeriksa hak aksesnya (audit keamanan K2/T1).
Route::get('berkas/{path}', BerkasRahasiaController::class)
    ->where('path', '.*')
    ->middleware('signed:relative')
    ->name('berkas.lihat');

Route::middleware(['auth', 'verified'])->group(function () {
    // Dashboard dispatcher — redirect ke dashboard per role
    Route::get('dashboard', function () {
        $user = Auth::user();

        // Urutan diperiksa dari role paling spesifik. Super-admin sengaja paling akhir
        // supaya ia mendapat tampilan executive yang menyeluruh, bukan salah satu
        // dashboard role lain — tapi ia tetap bisa melihat semuanya lewat pemilih
        // tampilan di header.
        return redirect(match (true) {
            $user->hasAnyRole(['direktur', 'advisor']) => route('dashboard.direksi'),
            $user->hasAnyRole(['finance', 'staf-keuangan']) => route('dashboard.finance'),
            $user->hasRole('project-manager') => route('dashboard.pm'),
            $user->hasRole('admin-kpr') => route('dashboard.kpr'),
            $user->hasRole('admin-sales') => route('dashboard.sales'),
            $user->hasRole('admin-teknik') => route('dashboard.teknik'),
            $user->hasRole('admin-legal') => route('dashboard.legal'),
            default => route('dashboard.executive'), // super-admin & sisanya
        });
    })->name('dashboard');

    // Tiap dashboard dikunci ke rolenya. Tanpa ini, siapa pun yang sudah login bisa
    // mengetik /dashboard/executive dan melihat piutang, kas masuk, serta tunggakan —
    // termasuk admin teknik yang izinnya hanya memperbarui progres bangunan.
    // Super-admin selalu diizinkan supaya pemilih tampilan di header tetap berfungsi.
    Route::middleware('role:super-admin')->group(function () {
        Route::livewire('dashboard/executive', 'pages::dashboard.executive')->name('dashboard.executive');
    });
    Route::middleware('role:project-manager|super-admin')->group(function () {
        Route::livewire('dashboard/pm', 'pages::dashboard.pm')->name('dashboard.pm');
    });
    Route::middleware('role:finance|staf-keuangan|super-admin')->group(function () {
        Route::livewire('dashboard/finance', 'pages::dashboard.finance')->name('dashboard.finance');
    });
    Route::middleware('role:direktur|advisor|super-admin')->group(function () {
        Route::livewire('dashboard/direksi', 'pages::dashboard.direksi')->name('dashboard.direksi');
    });
    Route::middleware('role:admin-kpr|super-admin')->group(function () {
        Route::livewire('dashboard/kpr', 'pages::dashboard.kpr')->name('dashboard.kpr');
    });
    Route::middleware('role:admin-sales|super-admin')->group(function () {
        Route::livewire('dashboard/sales', 'pages::dashboard.sales')->name('dashboard.sales');
    });
    Route::middleware('role:admin-teknik|super-admin')->group(function () {
        Route::livewire('dashboard/teknik', 'pages::dashboard.teknik')->name('dashboard.teknik');
    });
    Route::middleware('role:admin-legal|super-admin')->group(function () {
        Route::livewire('dashboard/legal', 'pages::dashboard.legal')->name('dashboard.legal');
    });

    // USER AKSES — kelola user & role sistem pusat (super-admin)
    Route::middleware('permission:user.kelola')->group(function () {
        Route::livewire('user-akses', 'pages::master.user')->name('user-akses.index');
        // Pengaturan Notifikasi: kejadian per peran untuk lonceng + HP, saklar, jam tenang, HP aktif.
        Route::livewire('user-akses/notifikasi', 'pages::master.notifikasi')->name('user-akses.notifikasi');
    });

    // PERIZINAN — Data Sertifikat (Admin Legal): satu tabel dokumen legal per unit,
    // dari PBG sampai balik nama. Alur tiga langkah lama (pengajuan → input →
    // serah bank) beserta halaman arsipnya (pages::perizinan.sertifikat)
    // disembunyikan — tidak ditautkan dari mana pun, tapi berkasnya tetap ada.
    Route::prefix('perizinan')->name('perizinan.')->group(function () {
        Route::middleware('permission:legal.lihat|legal.pengajuan.kelola|legal.sertifikat.kelola|legal.serahterima.kelola')
            ->group(function () {
                Route::livewire('sertifikat', 'pages::perizinan.data-sertifikat')->name('sertifikat.index');
            });
        Route::middleware('permission:legal.pengajuan.kelola')->group(function () {
            Route::livewire('sertifikat/pengajuan', 'pages::perizinan.sertifikat-pengajuan')->name('sertifikat.pengajuan');
        });
        Route::middleware('permission:legal.sertifikat.kelola')->group(function () {
            Route::livewire('sertifikat/input', 'pages::perizinan.sertifikat-input')->name('sertifikat.input');
        });
        Route::middleware('permission:legal.serahterima.kelola')->group(function () {
            Route::livewire('sertifikat/serah-bank', 'pages::perizinan.sertifikat-serah-bank')->name('sertifikat.serah-bank');
        });
    });

    // MASTER — permission granular per entitas (spatie OR syntax: "master.kelola|master.<x>.kelola")
    Route::prefix('master')->name('master.')->group(function () {
        Route::middleware('permission:master.kelola|master.perusahaan.kelola|lihat.semua')->group(function () {
            Route::livewire('perusahaan', 'pages::master.perusahaan')->name('perusahaan.index');
            Route::livewire('bank', 'pages::master.bank')->name('bank.index');
        });
        Route::middleware('permission:master.kelola|master.proyek.kelola|lihat.semua')->group(function () {
            Route::livewire('proyek', 'pages::master.proyek')->name('proyek.index');
            Route::livewire('proyek/{id}/siteplan-mapping', 'pages::master.proyek-siteplan-mapping')
                ->middleware('permission:master.kelola|master.proyek.kelola')->name('proyek.siteplan-mapping');
        });
        Route::middleware('permission:master.kelola|master.tipe.kelola|lihat.semua')->group(function () {
            Route::livewire('tipe-rumah', 'pages::master.tipe-rumah')->name('tipe-rumah.index');
        });
        Route::middleware('permission:master.kelola|master.rumah.kelola|lihat.semua')->group(function () {
            Route::livewire('rumah', 'pages::master.rumah')->name('rumah.index');
        });
        Route::middleware('permission:master.kelola|master.va.kelola|lihat.semua')->group(function () {
            Route::livewire('virtual-account', 'pages::master.virtual-account')->name('virtual-account.index');
        });
        Route::middleware('permission:master.kelola|master.bankkpr.kelola|lihat.semua')->group(function () {
            Route::livewire('bank-kpr', 'pages::master.bank-kpr')->name('bank-kpr.index');
        });
        Route::middleware('permission:master.kelola|master.customer.kelola|lihat.semua')->group(function () {
            Route::livewire('customer', 'pages::master.customer')->name('customer.index');
            Route::livewire('prospect-customer', 'pages::master.prospect-customer')->name('prospect-customer.index');
        });
        Route::middleware('permission:master.kelola|master.sales.kelola|lihat.semua')->group(function () {
            Route::livewire('sales', 'pages::master.sales')->name('sales.index');
        });
        Route::middleware('permission:master.kelola|master.notaris.kelola|lihat.semua')->group(function () {
            Route::livewire('notaris', 'pages::master.notaris')->name('notaris.index');
        });
        Route::middleware('permission:master.kelola|master.subcon.kelola|lihat.semua')->group(function () {
            Route::livewire('subcon', 'pages::master.subcon')->name('subcon.index');
            Route::livewire('subcon/registrasi', 'pages::master.subcon-create')
                ->middleware('permission:master.kelola|master.subcon.kelola')->name('subcon.create');
            Route::livewire('subcon/{id}', 'pages::master.subcon-show')
                ->name('subcon.show')->where('id', '[0-9]+');
        });
        Route::middleware('permission:master.kelola|master.supplier.kelola|lihat.semua')->group(function () {
            Route::livewire('supplier', 'pages::master.supplier')->name('supplier.index');
        });
        Route::middleware('permission:master.kelola|master.coa.kelola|lihat.semua')->group(function () {
            Route::livewire('coa', 'pages::master.coa')->name('coa.index');
        });
        Route::middleware('permission:master.kelola|lihat.semua')->group(function () {
            Route::livewire('alasan-pembatalan', 'pages::master.alasan-pembatalan')->name('alasan-pembatalan.index');
        });
    });

    // MARKETING — Target/RAB
    Route::middleware('permission:promo.kelola|lihat.semua')->prefix('marketing')->name('marketing.')->group(function () {
        Route::livewire('promo', 'pages::marketing.promo-penjualan')->name('promo.index');
    });

    Route::middleware('permission:target.kelola|lihat.semua')->prefix('marketing')->name('marketing.')->group(function () {
        Route::livewire('target', 'pages::marketing.target')->name('target.index');
    });

    // APPROVAL — Project Manager approve SPR
    Route::middleware('permission:spr.approve')->prefix('approval')->name('approval.')->group(function () {
        Route::livewire('spr', 'pages::approval.spr-list')->name('spr.index');
        Route::livewire('spr/{id}', 'pages::approval.spr-show')->name('spr.show')->where('id', '[0-9]+');
    });

    // PEMBERKASAN — Admin KPR track proses berkas customer ke bank
    Route::middleware('permission:pemberkasan.lihat|pemberkasan.kelola')->prefix('pemberkasan')->name('pemberkasan.')->group(function () {
        Route::livewire('input', 'pages::pemberkasan.input')->name('input.index');
    });

    // RENCANA AKAD — penjadwalan akad berjamaah, lanjutan dari pemberkasan
    Route::middleware('permission:rencanaakad.lihat|rencanaakad.kelola|rencanaakad.mengetahui|rencanaakad.approve')
        ->prefix('pemberkasan')->name('pemberkasan.')->group(function () {
            Route::livewire('rencana-akad', 'pages::pemberkasan.rencana-akad')->name('rencana-akad.index');
            Route::livewire('rencana-akad/blok', 'pages::pemberkasan.rencana-akad-blok')->name('rencana-akad.blok');

            // Halaman approval khusus PM (menyetujui rencana akad jadi "Diketahui").
            // Middleware permission diletakkan di Livewire component (mount) supaya
            // pola Route::livewire() tetap konsisten dengan halaman lain.
            Route::livewire('approval-rencana-akad', 'pages::pemberkasan.approval-rencana-akad')
                ->name('approval-rencana-akad.index');

            Route::livewire('rencana-akad/{id}', 'pages::pemberkasan.rencana-akad-show')
                ->name('rencana-akad.show')->where('id', '[0-9]+');

            // Cetak & export per rencana
            Route::get('rencana-akad/{id}/cetak/aju-dana', [RencanaAkadCetakController::class, 'ajuDana'])
                ->name('rencana-akad.cetak.aju-dana')->where('id', '[0-9]+');
            Route::get('rencana-akad/{id}/export/xlsx', [RencanaAkadCetakController::class, 'xlsx'])
                ->name('rencana-akad.export.xlsx')->where('id', '[0-9]+');
        });

    // MATRIX — laporan Mikro/Makro/Non Lot/Akad langsung dari data sistem. Sejak 14 Des 2026
    // berkas Excel Matrix tidak diunggah lagi; alamat laporan unggahan & halaman unggah lama
    // dialihkan ke sini supaya tautan yang tersimpan tidak putus.
    Route::prefix('matrix')->name('matrix.')->middleware('permission:matrix.lihat|matrix.kelola')->group(function () {
        Route::livewire('sistem', 'pages::matrix.sistem')->name('sistem');
        Route::redirect('monitoring-akad', '/matrix/sistem')->name('monitoring-akad');
        Route::redirect('unggah', '/matrix/sistem')->name('upload');
    });

    // TEKNIK — Admin Teknik input progres fisik + LOT rumah (view tanpa harga)
    // TEKNIK — bobot pekerjaan & SPK pembangunan. Penerbitan SPK mengikuti alur DDM
    // (permintaan → persetujuan → terbit); progres sesudahnya meniru Opname Teknik Delta.
    Route::prefix('teknik')->name('teknik.')->group(function () {
        Route::livewire('bobot', 'pages::teknik.bobot')->middleware('permission:teknik.bobot.kelola')->name('bobot.index');
        Route::middleware('permission:teknik.spk.kelola')->group(function () {
            Route::livewire('spk/baru', 'pages::teknik.spk-form')->name('spk.create');
            Route::livewire('spk/{id}/ubah', 'pages::teknik.spk-form')->whereNumber('id')->name('spk.edit');
        });
        Route::middleware('permission:teknik.spk.lihat')->group(function () {
            Route::livewire('spk', 'pages::teknik.spk')->name('spk.index');
            // Rekap Progress Mingguan per SPK dari unggahan Excel Teknik (14 Des 2026).
            Route::livewire('rekap-mingguan', 'pages::teknik.rekap-mingguan')->name('rekap-mingguan');
            Route::livewire('progres-unit', 'pages::teknik.progres-unit')->name('progres-unit');
            Route::livewire('spk/{id}', 'pages::teknik.spk-show')->whereNumber('id')->name('spk.show');
        });
    });

    Route::middleware('permission:teknik.rumah.lihat')->prefix('teknik')->name('teknik.')->group(function () {
        Route::livewire('rumah', 'pages::teknik.rumah')->name('rumah.index');
        // Excel progres mingguan Admin Teknik — sumber progres & LOT sejak 10 Des 2026.
        Route::livewire('unggah-progres', 'pages::teknik.unggah-progres')
            ->middleware('permission:teknik.rumah.update')->name('unggah-progres');
    });

    // FINANCE — proses approval, jurnal, dll
    Route::middleware('permission:pembayaran.kelola|lihat.semua')->prefix('finance')->name('finance.')->group(function () {
        Route::livewire('penerimaan-konsumen', 'pages::finance.penerimaan-konsumen')->name('penerimaan-konsumen.index');
        Route::livewire('tempel-materai', 'pages::finance.tempel-materai')->name('tempel-materai.index');
    });

    // PANDUAN — PDF cara pakai per modul. Hanya bisa dibuka setelah login dan oleh orang yang
    // punya izin modulnya (isinya screenshot data), tidak lewat folder public.
    Route::livewire('panduan', 'pages::panduan.index')->name('panduan.index');
    // Rekap siapa sudah membaca — didaftarkan sebelum panduan/{kunci} supaya "rekap" tidak dianggap kunci.
    Route::livewire('panduan/rekap', 'pages::panduan.rekap')
        ->middleware('role:direktur|super-admin')
        ->name('panduan.rekap');
    Route::get('panduan/{kunci}', function (Request $request, string $kunci) {
        abort_unless(Panduan::tersedia($kunci), 404);
        abort_unless(Panduan::bolehLihat($request->user(), $kunci), 403);

        // Yang dilacak hanya peran yang wajib membaca. Penampil PDF browser bisa meminta berkas
        // sepotong-sepotong; yang dihitung hanya permintaan awal.
        if (Panduan::wajibBaca($request->user(), $kunci)
            && str_starts_with((string) $request->header('Range', 'bytes=0-'), 'bytes=0-')) {
            Panduan::catatDibuka($request->user(), $kunci);
        }

        return Panduan::respons($kunci, $request->boolean('unduh'));
    })->where('kunci', '[a-z0-9-]+')->name('panduan.buka');

    // PEMBELIAN — PR → review FAT → [direktur bila di atas batas] → PO → bayar dulu → barang datang.
    // Tiap aksi di halaman juga memeriksa izinnya sendiri; middleware di sini hanya pintu masuk.
    Route::prefix('pembelian')->name('pembelian.')->group(function () {
        Route::middleware('permission:pembelian.minta|pembelian.review|pembelian.anggaran|pembelian.po|pembelian.lihat')->group(function () {
            Route::livewire('permintaan', 'pages::pembelian.permintaan')->name('permintaan.index');
            Route::livewire('permintaan/{id}', 'pages::pembelian.permintaan-show')
                ->name('permintaan.show')->where('id', '[0-9]+');
        });
        Route::middleware('permission:pembelian.minta')->group(function () {
            Route::livewire('permintaan/baru', 'pages::pembelian.permintaan-form')->name('permintaan.create');
            Route::livewire('permintaan/{id}/ubah', 'pages::pembelian.permintaan-form')
                ->name('permintaan.edit')->where('id', '[0-9]+');
        });
        Route::middleware('permission:pembelian.po')->group(function () {
            Route::livewire('permintaan/{id}/po', 'pages::pembelian.po-form')
                ->name('po.create')->where('id', '[0-9]+');
        });
        Route::middleware('permission:pembelian.po|pembelian.bayar|pembelian.terima|pembelian.lihat')->group(function () {
            Route::livewire('po', 'pages::pembelian.po')->name('po.index');
            Route::livewire('po/{id}', 'pages::pembelian.po-show')->name('po.show')->where('id', '[0-9]+');
            Route::get('po/{id}/cetak', function (int $id) {
                $pesanan = PesananPembelian::with(['item', 'supplier.bank', 'permintaan.proyek', 'createdBy'])->findOrFail($id);
                abort_if($pesanan->status === 'batal', 404);

                return view('exports.po-print', ['pesanan' => $pesanan, 'perusahaan' => Perusahaan::first()]);
            })->where('id', '[0-9]+')->name('po.cetak');
        });
        Route::middleware('permission:pembelian.review|pembelian.anggaran|pembelian.po|pembelian.bayar|pembelian.lihat')->group(function () {
            Route::livewire('laporan', 'pages::pembelian.laporan')->name('laporan');
        });
        Route::middleware('permission:pembelian.anggaran')->group(function () {
            Route::livewire('pengaturan', 'pages::pembelian.pengaturan')->name('pengaturan');
        });
    });

    // AKUNTING — Input Jurnal (Umum/Bank/Kas Kecil) + Buku Besar
    Route::prefix('akunting')->name('akunting.')->group(function () {
        // Landing page 3 card: butuh minimal salah satu permission jurnal
        Route::livewire('input-jurnal', 'pages::akunting.input-jurnal')
            ->middleware('permission:jurnal.umum.kelola|jurnal.bank.kelola|jurnal.kaskecil.kelola')
            ->name('input-jurnal.index');

        // Jurnal Umum
        Route::middleware('permission:jurnal.umum.kelola|lihat.semua')->group(function () {
            Route::livewire('jurnal-umum', 'pages::akunting.jurnal-umum')->name('jurnal-umum.index');
        });

        // Pratinjau berkas pendukung — dipakai Jurnal Umum & Buku Besar, jadi izinnya
        // salah satu dari keduanya (direktur ikut boleh memeriksa buktinya).
        Route::get('jurnal-lampiran/{lampiran}/pratinjau', JurnalLampiranController::class)
            ->middleware('permission:jurnal.umum.kelola|bukubesar.lihat')
            ->name('jurnal-lampiran.pratinjau');

        // Buku Besar
        Route::middleware('permission:bukubesar.lihat')->group(function () {
            Route::livewire('buku-besar', 'pages::akunting.buku-besar')->name('buku-besar.index');
            Route::get('buku-besar/print', function () {
                return app(BukuBesarPdfController::class)->__invoke(request());
            })->name('buku-besar.print');
        });

        // Laba Rugi
        Route::middleware('permission:labarugi.lihat')->group(function () {
            Route::livewire('laba-rugi', 'pages::akunting.laba-rugi')->name('laba-rugi.index');
            Route::get('laba-rugi/print', [LaporanAkuntingPdfController::class, 'labaRugi'])
                ->name('laba-rugi.print');
            Route::get('laba-rugi/excel', [LaporanAkuntingPdfController::class, 'labaRugiExcel'])
                ->name('laba-rugi.excel');

            // Akumulasi & perbandingan laba rugi per bulan dalam satu tahun
            Route::livewire('laba-rugi-tahunan', 'pages::akunting.laba-rugi-tahunan')
                ->name('laba-rugi-tahunan.index');
            Route::get('laba-rugi-tahunan/print', [LaporanAkuntingPdfController::class, 'labaRugiTahunan'])
                ->name('laba-rugi-tahunan.print');
        });

        // Neraca
        Route::middleware('permission:neraca.lihat')->group(function () {
            Route::livewire('neraca', 'pages::akunting.neraca')->name('neraca.index');
            Route::get('neraca/print', [LaporanAkuntingPdfController::class, 'neraca'])
                ->name('neraca.print');
            Route::get('neraca/excel', [LaporanAkuntingPdfController::class, 'neracaExcel'])
                ->name('neraca.excel');
        });

        // Neraca Saldo (Trial Balance)
        Route::middleware('permission:neracasaldo.lihat')->group(function () {
            Route::livewire('neraca-saldo', 'pages::akunting.neraca-saldo')->name('neraca-saldo.index');
            Route::get('neraca-saldo/print', [LaporanAkuntingPdfController::class, 'neracaSaldo'])
                ->name('neraca-saldo.print');
            Route::get('neraca-saldo/excel', [LaporanAkuntingPdfController::class, 'neracaSaldoExcel'])
                ->name('neraca-saldo.excel');
        });

        // Neraca Lajur (Worksheet 10 kolom)
        Route::middleware('permission:neracalajur.lihat')->group(function () {
            Route::livewire('neraca-lajur', 'pages::akunting.neraca-lajur')->name('neraca-lajur.index');
            Route::get('neraca-lajur/print', [LaporanAkuntingPdfController::class, 'neracaLajur'])
                ->name('neraca-lajur.print');
            Route::get('neraca-lajur/excel', [LaporanAkuntingPdfController::class, 'neracaLajurExcel'])
                ->name('neraca-lajur.excel');
        });

        // Arus Kas (Cash Flow Statement)
        Route::middleware('permission:aruskas.lihat')->group(function () {
            Route::livewire('arus-kas', 'pages::akunting.arus-kas')->name('arus-kas.index');
            Route::get('arus-kas/print', [LaporanAkuntingPdfController::class, 'arusKas'])
                ->name('arus-kas.print');
            Route::get('arus-kas/excel', [LaporanAkuntingPdfController::class, 'arusKasExcel'])
                ->name('arus-kas.excel');
        });

        // Kas & Bank (dashboard saldo per akun kas/bank)
        Route::middleware('permission:kasbank.lihat')->group(function () {
            Route::livewire('kas-bank', 'pages::akunting.kas-bank')->name('kas-bank.index');
        });

        // Aktiva Tetap
        Route::middleware('permission:aktivatetap.lihat')->group(function () {
            Route::livewire('aktiva-tetap', 'pages::akunting.aktiva-tetap')->name('aktiva-tetap.index');
            Route::get('aktiva-tetap/print', [LaporanAkuntingPdfController::class, 'aktivaTetap'])
                ->name('aktiva-tetap.print');
            Route::get('aktiva-tetap/excel', [LaporanAkuntingPdfController::class, 'aktivaTetapExcel'])
                ->name('aktiva-tetap.excel');
        });

    });

    // LAPORAN — laporan penjualan, stock, realisasi, outstanding, pembatalan, sales performance
    Route::middleware('permission:laporan.lihat')->prefix('laporan')->name('laporan.')->group(function () {
        Route::livewire('/', 'pages::laporan.index')->name('index');
    });

    // SITEPLAN (17 Des 2026) — keadaan penjualan tiap kavling di gambar siteplan; menu utama di
    // bawah Dashboard. Izinnya sama dengan Laporan Matrix (keputusan user).
    Route::livewire('siteplan', 'pages::siteplan.index')
        ->middleware('permission:matrix.lihat|matrix.kelola')->name('siteplan.index');

    // MONITORING — seluruh aktivitas bisnis, realtime. Log User sudah dilebur ke sini,
    // jadi pemegang izin log.lihat yang lama tetap bisa membukanya.
    Route::middleware('permission:monitoring.lihat|log.lihat')->prefix('monitoring')->name('monitoring.')->group(function () {
        Route::livewire('/', 'pages::monitoring.index')->name('index');
    });
    Route::redirect('log-user', 'monitoring');

    // MARKETING — hub SPR + sub-page (list, detail, pembatalan)
    Route::middleware('permission:spr.lihat')->prefix('marketing')->name('marketing.')->group(function () {
        Route::livewire('spr', 'pages::marketing.spr')->name('spr.index');          // hub
        Route::livewire('spr/data', 'pages::marketing.spr-list')->name('spr.list'); // list
        Route::livewire('spr/{id}', 'pages::marketing.spr-show')->name('spr.show')->where('id', '[0-9]+'); // detail
        Route::get('spr/{id}/print', function (int $id) {
            $spr = Spr::with([
                'prospectCustomer.tempatKerja',
                'rumah.tipeRumah',
                'rumah.proyek',
                'rumah.virtualAccount.bank',
                'sales',
                'utjConfirmedBy',
                'approvedBy',
                'pmApprovedBy',
                'terminPembayaran',
            ])->findOrFail($id);

            abort_if($spr->status !== 'approved', 403, 'Hanya SPR yang UTJ-nya sudah dikonfirmasi Keuangan yang bisa dicetak.');
            // Note: guard pm_approved_at dihapus. Alur baru (fitur #6):
            // Keuangan perlu download PDF SPR SEBELUM bubuhkan e-Meterai — jadi harus bisa print
            // meskipun PM belum approve. Tampilan draft/final dibedakan lewat watermark di dokumen.

            return view('exports.spr-print', ['spr' => $spr]);
        })->where('id', '[0-9]+')->middleware('permission:spr.cetak')->name('spr.print');
        Route::get('spr/{id}/kuitansi/{realisasiId}', function (int $id, int $realisasiId) {
            $spr = Spr::with([
                'prospectCustomer',
                'rumah.proyek',
                'rumah.tipeRumah',
                'rumah.virtualAccount.bank',
                'sales',
            ])->findOrFail($id);
            $realisasi = SprRealisasiPembayaran::where('spr_id', $spr->id)
                ->with('inputBy')
                ->findOrFail($realisasiId);
            $perusahaan = Perusahaan::first();

            return view('exports.kuitansi-print', compact('spr', 'realisasi', 'perusahaan'));
        })->where(['id' => '[0-9]+', 'realisasiId' => '[0-9]+'])->name('spr.kuitansi');
        // Biaya tambahan unit: satu cetakan dua lembar — Surat Pernyataan konsumen & SPR Lembar Kedua (jadwal termin), 14 Des 2026.
        Route::get('spr/{id}/biaya-tambahan', function (int $id) {
            $spr = Spr::with(['prospectCustomer', 'rumah.proyek', 'rumah.tipeRumah', 'sales', 'terminPembayaran'])->findOrFail($id);
            abort_unless((float) $spr->rumah?->biaya_tambahan > 0, 404, 'Unit ini tidak punya biaya tambahan.');

            return view('exports.biaya-tambahan-cetak', [
                'spr' => $spr,
                'perusahaan' => Perusahaan::first(),
            ]);
        })->where('id', '[0-9]+')->name('spr.biaya-tambahan.cetak');
        // Lihat PDF materai final (untuk admin/sales — tampilkan file yang di-upload Keuangan)
        Route::get('spr/{id}/materai-pdf', function (int $id) {
            $spr = Spr::findOrFail($id);
            abort_if(! $spr->materai_file_path, 404, 'File materai belum tersedia.');
            $path = BerkasRahasia::jalur($spr->materai_file_path);
            abort_unless($path, 404, 'File tidak ditemukan.');

            return response()->file($path, ['Content-Type' => 'application/pdf']);
        })->where('id', '[0-9]+')->middleware('permission:spr.cetak')->name('spr.materai-pdf');
        // Pembatalan SPR
        Route::livewire('spr-batal', 'pages::marketing.spr-pembatalan-list')->name('spr-batal.list');
        Route::livewire('spr-batal/input', 'pages::marketing.spr-pembatalan-input')->name('spr-batal.input');

        // Pindah Kavling (Switching)
        Route::middleware('permission:spr.pindah-unit')->group(function () {
            Route::livewire('spr-pindah', 'pages::marketing.spr-pindah-list')->name('spr-pindah.list');
            Route::livewire('spr-pindah/{id}', 'pages::marketing.spr-pindah-show')
                ->where('id', '[0-9]+')->name('spr-pindah.show');
        });
    });
});

// ============== DBOS (Sales lapangan, guard 'sales') ==============
Route::prefix('dbos')->name('dbos.')->group(function () {
    Route::livewire('login', 'pages::dbos.login')->name('login');

    Route::post('logout', function () {
        Auth::guard('sales')->logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect()->route('dbos.login');
    })->name('logout');

    Route::middleware('auth:sales')->group(function () {
        // HOME dispatcher: pimpinan → pimpinan.home, sales lapangan → sales-home
        Route::get('/', function () {
            /** @var Sales $sales */
            $sales = Auth::guard('sales')->user();

            return $sales->isPimpinan()
                ? redirect()->route('dbos.pimpinan.home')
                : redirect()->route('dbos.sales-home');
        })->name('home');

        // PANDUAN DBOS (PDF) — untuk sales lapangan dan pimpinan; pembukaan dan konfirmasi
        // bacanya tercatat di rekap pembaca panduan.
        Route::get('panduan', function (Request $request) {
            abort_unless(Panduan::tersedia('dbos'), 404);
            if (str_starts_with((string) $request->header('Range', 'bytes=0-'), 'bytes=0-')) {
                Panduan::catatDibuka($request->user('sales'), 'dbos');
            }

            return Panduan::respons('dbos', $request->boolean('unduh'));
        })->name('panduan');
        Route::post('panduan/baca', function (Request $request) {
            abort_unless(Panduan::tersedia('dbos'), 404);

            return back()->with('panduan_pesan', Panduan::konfirmasiBaca($request->user('sales'), 'dbos')
                ? __('Terima kasih, panduan DBOS tercatat sudah kamu baca.')
                : __('Buka panduannya dulu, baru konfirmasi setelah selesai membaca.'));
        })->name('panduan.baca');

        // ========== SALES LAPANGAN ZONE (pimpinan diblok) ==========
        Route::middleware('sales.lapangan')->group(function () {
            Route::livewire('home', 'pages::dbos.home')->name('sales-home');
            Route::livewire('profil', 'pages::dbos.profil')->name('profil');
            Route::livewire('cara-kerja', 'pages::dbos.cara-kerja')->name('cara-kerja');

            // DATABASE prospect customer
            Route::livewire('database', 'pages::dbos.database.index')->name('database.index');
            Route::livewire('database/create', 'pages::dbos.database.form')->name('database.create');
            Route::livewire('database/{id}/edit', 'pages::dbos.database.form')->name('database.edit');

            // BOOKING — list & create flow
            Route::livewire('booking', 'pages::dbos.booking.index')->name('booking.index');
            Route::livewire('booking/baru', 'pages::dbos.booking.picker')->name('booking.create');
            Route::livewire('booking/proyek/{id}', 'pages::dbos.booking.blok')->name('booking.blok');
            Route::livewire('booking/proyek/{id}/blok/{blok}', 'pages::dbos.booking.unit')->name('booking.unit');
            Route::livewire('booking/unit/{id}', 'pages::dbos.booking.form')->name('booking.form');

            // SPR — list, form 4-step, view detail
            Route::livewire('spr', 'pages::dbos.spr.index')->name('spr.index');
            Route::livewire('spr/buat/{bookingId}', 'pages::dbos.spr.form')->name('spr.create');
            Route::livewire('spr/{id}', 'pages::dbos.spr.show')->name('spr.show');
        });

        // ========== PIMPINAN ZONE (sales lapangan diblok) ==========
        Route::middleware('pimpinan')->prefix('pimpinan')->name('pimpinan.')->group(function () {
            Route::livewire('/', 'pages::dbos.pimpinan.home')->name('home');

            Route::livewire('anggota', 'pages::dbos.pimpinan.anggota.index')->name('anggota.index');
            Route::livewire('anggota/compare', 'pages::dbos.pimpinan.anggota.compare')->name('anggota.compare');
            Route::livewire('anggota/{id}', 'pages::dbos.pimpinan.anggota.show')->name('anggota.show');

            Route::livewire('prospect', 'pages::dbos.pimpinan.prospect.index')->name('prospect.index');
            Route::livewire('prospect/{id}', 'pages::dbos.pimpinan.prospect.show')->name('prospect.show');

            Route::livewire('booking', 'pages::dbos.pimpinan.booking.index')->name('booking.index');
            Route::livewire('booking/{id}', 'pages::dbos.pimpinan.booking.show')->name('booking.show');

            Route::livewire('spr', 'pages::dbos.pimpinan.spr.index')->name('spr.index');

            Route::livewire('activity', 'pages::dbos.pimpinan.activity')->name('activity');

            Route::livewire('profil', 'pages::dbos.pimpinan.profil')->name('profil');
        });
    });
});

require __DIR__.'/settings.php';
