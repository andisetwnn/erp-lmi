<?php

namespace App\Support;

use App\Models\Akunting\Jurnal;
use App\Models\Master\BiayaTambahanRealisasi;
use App\Models\Master\Booking;
use App\Models\Master\RencanaAkad;
use App\Models\Master\Rumah;
use App\Models\Master\Sertifikat;
use App\Models\Master\SertifikatPengajuan;
use App\Models\Master\SertifikatSerahTerima;
use App\Models\Master\Spr;
use App\Models\Master\SprRealisasiPembayaran;
use App\Models\Master\TipeRumah;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Log business events untuk Monitoring page.
 * Kategori (log_name): penjualan, keuangan, unit, tipe_rumah, legal, kpr, akunting, pembelian, akses.
 * Event: 'spr.submitted', 'spr.approved', dll — pakai naming subject.action.
 */
class BusinessActivityLogger
{
    /**
     * Label formal untuk event → dipakai di UI (Log User, Monitoring, Notif bell).
     */
    public const EVENT_LABELS = [
        // Penjualan
        'booking.created' => 'Booking Baru',
        'spr.submitted' => 'SPR Diajukan',
        'spr.approved' => 'SPR Disetujui',
        'spr.menunggu_pm' => 'SPR Menunggu Persetujuan PM',
        'spr.disetujui_pm' => 'SPR Disetujui PM',
        'spr.batal_disetujui_pm' => 'Persetujuan PM Dibatalkan',
        'spr.rejected' => 'SPR Ditolak',
        'spr.cancelled' => 'SPR Dibatalkan',
        'spr.akad' => 'Akad Kredit',
        'spr.switched' => 'Pindah Kavling',
        'spr.swapped' => 'Swap Kavling (2 SPR)',
        'konsumen.signed' => 'Konsumen Tanda Tangan',
        'konsumen.ttd_direset' => 'TTD Konsumen Direset',
        // Keuangan
        'utj.verified' => 'UTJ Diverifikasi',
        'realisasi.created' => 'Realisasi Pembayaran',
        'realisasi.updated' => 'Realisasi Diubah',
        'realisasi.deleted' => 'Realisasi Dihapus',
        'refund.processed' => 'Refund Diproses',
        'materai.stamped' => 'e-Materai Ditempel',
        // Unit
        'unit.created' => 'Unit Baru',
        'unit.updated' => 'Unit Diubah',
        'unit.status_changed' => 'Status Unit Berubah',
        // Tipe Rumah
        'tipe.created' => 'Tipe Rumah Baru',
        'tipe.updated' => 'Tipe Rumah Diubah',
        'tipe.deleted' => 'Tipe Rumah Dihapus',
        // Legal — pecah sertifikat
        'sertifikat.diajukan' => 'Pengajuan Pecah Sertifikat',
        'sertifikat.terbit' => 'Sertifikat Terbit',
        'sertifikat.diperbarui' => 'Data Sertifikat Diperbarui',
        'sertifikat.ke_bank' => 'Sertifikat Diserahkan ke Bank',
        'sertifikat.bast_dibatalkan' => 'Serah Terima Bank Dibatalkan',
        // Keuangan — biaya tambahan unit
        'biaya_tambahan.dibayar' => 'Biaya Tambahan Dibayar',
        'legal.diimpor' => 'Data Sertifikat Diimpor',
        'biaya_tambahan.dikoreksi' => 'Biaya Tambahan Dikoreksi',
        'biaya_tambahan.dihapus' => 'Biaya Tambahan Dihapus',
        'biaya_tambahan.direfund' => 'Biaya Tambahan Direfund',
        // Pemberkasan KPR
        'pemberkasan.bank' => 'Bank KPR Dipilih',
        'pemberkasan.berkas' => 'Berkas Lengkap',
        'pemberkasan.wawancara' => 'Wawancara Bank',
        'pemberkasan.sp3k' => 'SP3K',
        'pemberkasan.lpa' => 'LPA',
        'pemberkasan.npwp' => 'NPWP Konsumen Diperbarui',
        'rencana_akad.dibuat' => 'Rencana Akad Dibuat',
        'rencana_akad.diajukan' => 'Rencana Akad Diajukan',
        'rencana_akad.diketahui' => 'Rencana Akad Diketahui PM',
        'rencana_akad.fix' => 'Rencana Akad Selesai',
        'rencana_akad.dikembalikan' => 'Rencana Akad Dikembalikan',
        'rencana_akad.batal' => 'Rencana Akad Dibatalkan',
        // Akunting
        'jurnal.dibuat' => 'Jurnal Dibuat',
        'jurnal.diubah' => 'Jurnal Diubah',
        'jurnal.diposting' => 'Jurnal Diposting',
        'jurnal.dibalik' => 'Jurnal Dibalik',
        'jurnal.dihapus' => 'Jurnal Dihapus',
        'jurnal.diimpor' => 'Jurnal Diimpor',
        'jurnal.diposting_massal' => 'Jurnal Diposting Sekaligus',
        // Pembelian
        'pr.diajukan' => 'PR Diajukan',
        'pr.disetujui' => 'PR Disetujui',
        'pr.diteruskan' => 'PR Diteruskan ke Direktur',
        'pr.dikembalikan' => 'PR Dikembalikan',
        'pr.ditolak' => 'PR Ditolak',
        'po.diterbitkan' => 'PO Diterbitkan',
        'po.dibayar' => 'PO Dibayar',
        'po.barang_datang' => 'Barang PO Datang',
        'po.dibatalkan' => 'PO Dibatalkan',
        'po.ditutup' => 'PO Ditutup',
        'po.dikembalikan' => 'Pengembalian dari Supplier',
        'supplier.dibuat' => 'Supplier Baru',
        'supplier.diubah' => 'Supplier Diubah',
        'supplier.dihapus' => 'Supplier Dihapus',
        'pengaturan_pembelian.diubah' => 'Pengaturan Pembelian Diubah',
        // Akses
        'user.dibuat' => 'User Baru',
        'user.diubah' => 'User Diubah',
        'user.diaktifkan' => 'User Diaktifkan',
        'user.dinonaktifkan' => 'User Dinonaktifkan',
        'user.sandi_direset' => 'Password Direset',
        'peran.dibuat' => 'Role Baru',
        'peran.diganti_nama' => 'Role Diganti Nama',
        'peran.dihapus' => 'Role Dihapus',
        'izin.diberikan' => 'Izin Diberikan',
        'izin.dicabut' => 'Izin Dicabut',
        'notifikasi.diubah' => 'Pengaturan Notifikasi Diubah',
    ];

    /** Nama status unit sebagaimana tampil di layar. */
    public const STATUS_UNIT = [
        'draft' => 'Draft',
        'available' => 'Tersedia',
        'booking' => 'Booking',
        'terjual' => 'Terjual',
    ];

    /** Konversi event code → label formal Indonesia. */
    public static function labelFor(?string $event): string
    {
        return self::EVENT_LABELS[$event ?? ''] ?? ($event ?? '—');
    }

    /**
     * Format description supaya lebih ringkas untuk display:
     * "SPR/2026/07/0190" → "#00190".
     * Menghandle log historis yang masih pakai format panjang.
     */
    public static function shortenDesc(?string $text): string
    {
        if (! $text) {
            return '';
        }

        // Match "SPR/YYYY/MM/XXXX" (optional # prefix), ganti dengan #XXXX (padded 5 digit).
        // Pakai delimiter ~ supaya karakter # bebas dipakai di dalam pattern tanpa konflik.
        return preg_replace_callback(
            '~#?SPR/\d{4}/\d{2}/(\d+)~',
            fn ($m) => '#'.str_pad($m[1], 5, '0', STR_PAD_LEFT),
            $text,
        );
    }

    public static function bookingCreated(Booking $booking): void
    {
        $unit = $booking->rumah?->kode_unit;
        $customer = $booking->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($booking)
            ->event('booking.created')
            ->withProperties([
                'unit' => $unit,
                'customer' => $customer,
                'proyek' => $booking->proyek?->nama_proyek,
                'sales' => $booking->sales?->nama,
            ])
            ->log("Booking unit {$unit} untuk {$customer}");
    }

    public static function sprSubmitted(Spr $spr): void
    {
        $unit = $spr->rumah?->kode_unit;
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('spr.submitted')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'unit' => $unit,
                'customer' => $customer,
                'nilai' => (float) $spr->total_harga,
                'sales' => $spr->sales?->nama,
            ])
            ->log("SPR #{$spr->nomor_display} diajukan · {$customer} · unit {$unit}");
    }

    public static function sprApproved(Spr $spr): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('spr.approved')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'nilai' => (float) $spr->total_harga,
            ])
            ->log("SPR #{$spr->nomor_display} disetujui · {$customer}");
    }

    /**
     * UTJ sudah dikonfirmasi Keuangan → SPR menunggu persetujuan Project Manager (28 Des 2026).
     * Menggantikan 'spr.approved' yang dulu dicatat di titik ini dan terbaca seolah PM sudah setuju.
     */
    public static function sprMenungguPm(Spr $spr): void
    {
        $spr->loadMissing('prospectCustomer', 'rumah');

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('spr.menunggu_pm')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $spr->prospectCustomer?->nama_lengkap,
                'unit' => $spr->rumah?->kode_unit,
            ])
            ->log("SPR #{$spr->nomor_display} menunggu persetujuan PM · ".($spr->prospectCustomer?->nama_lengkap ?? '—').' · unit '.($spr->rumah?->kode_unit ?? '—'));
    }

    /** Project Manager menyetujui atau membatalkan persetujuan SPR di menu Approval. */
    public static function sprPersetujuanPm(Spr $spr, bool $disetujui): void
    {
        $spr->loadMissing('prospectCustomer', 'rumah');

        $log = activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $spr->prospectCustomer?->nama_lengkap,
                'catatan' => $disetujui ? $spr->pm_catatan : null,
            ]);

        if ($disetujui) {
            $log->event('spr.disetujui_pm');
        } else {
            $log->event('spr.batal_disetujui_pm');
        }

        $log->log("SPR #{$spr->nomor_display} ".($disetujui ? 'disetujui PM' : 'batal disetujui PM').' · '.($spr->prospectCustomer?->nama_lengkap ?? '—'));
    }

    public static function sprRejected(Spr $spr, ?string $alasan = null): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('spr.rejected')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'alasan' => $alasan,
            ])
            ->log("SPR #{$spr->nomor_display} ditolak · {$customer}");
    }

    public static function sprCancelled(Spr $spr, ?string $alasan = null): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('spr.cancelled')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'alasan' => $alasan,
            ])
            ->log("SPR #{$spr->nomor_display} dibatalkan · {$customer}");
    }

    public static function sprAkad(Spr $spr): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('spr.akad')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'nilai' => (float) $spr->total_harga,
            ])
            ->log("SPR #{$spr->nomor_display} akad · {$customer}");
    }

    /** SPR di-pindah kavling (1 customer pindah ke unit baru — SPR lama voided, SPR baru dibuat). */
    public static function sprSwitched(Spr $sprLama, Spr $sprBaru, string $alasan, int $userId): void
    {
        $customer = $sprLama->prospectCustomer?->nama_lengkap ?? '—';
        $unitLama = $sprLama->rumah?->kode_unit ?? '—';
        $sprBaru->loadMissing('rumah');
        $unitBaru = $sprBaru->rumah?->kode_unit ?? '—';

        activity('penjualan')
            ->causedBy($userId)
            ->performedOn($sprBaru)
            ->event('spr.switched')
            ->withProperties([
                'spr_lama' => $sprLama->nomor_spr,
                'spr_baru' => $sprBaru->nomor_spr,
                'unit_lama' => $unitLama,
                'unit_baru' => $unitBaru,
                'customer' => $customer,
                'alasan' => $alasan,
            ])
            ->log("Pindah Kavling: {$customer} unit {$unitLama} → {$unitBaru} (SPR #{$sprLama->nomor_display} → #{$sprBaru->nomor_display})");
    }

    /** Swap 2 SPR (2 customer tukar unit atomic). */
    public static function sprSwapped(Spr $sprA, Spr $sprB, Spr $sprBaruA, Spr $sprBaruB, string $alasan, int $userId): void
    {
        $customerA = $sprA->prospectCustomer?->nama_lengkap ?? '—';
        $customerB = $sprB->prospectCustomer?->nama_lengkap ?? '—';
        $unitA = $sprA->rumah?->kode_unit ?? '—';
        $unitB = $sprB->rumah?->kode_unit ?? '—';

        activity('penjualan')
            ->causedBy($userId)
            ->performedOn($sprBaruA)
            ->event('spr.swapped')
            ->withProperties([
                'spr_a_lama' => $sprA->nomor_spr,
                'spr_b_lama' => $sprB->nomor_spr,
                'spr_a_baru' => $sprBaruA->nomor_spr,
                'spr_b_baru' => $sprBaruB->nomor_spr,
                'unit_a' => $unitA,
                'unit_b' => $unitB,
                'customer_a' => $customerA,
                'customer_b' => $customerB,
                'alasan' => $alasan,
            ])
            ->log("Swap Kavling: {$customerA} ({$unitA}) ↔ {$customerB} ({$unitB})");
    }

    /**
     * Konsumen tanda tangan digital via public page (no auth).
     * Causer = null (anonymous), tapi kita simpan info konsumen di properties.
     */
    public static function konsumenSigned(Spr $spr): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedByAnonymous()
            ->performedOn($spr)
            ->event('konsumen.signed')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'nilai' => (float) $spr->total_harga,
                'signed_at' => now()->toIso8601String(),
            ])
            ->log("Konsumen {$customer} tanda tangan SPR #{$spr->nomor_display}");
    }

    /**
     * TTD konsumen dibatalkan sebelum e-Materai — konsumen perlu tanda tangan ulang.
     * Rujukan gambar TTD lama disimpan di properties sebagai jejak.
     */
    public static function ttdKonsumenDireset(Spr $spr, string $sebab, ?CarbonInterface $ditandatanganiPada, ?string $ttdLama): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('penjualan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('konsumen.ttd_direset')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'sebab' => $sebab,
                'ditandatangani_pada' => $ditandatanganiPada?->toIso8601String(),
                'ttd_lama' => $ttdLama,
            ])
            ->log("TTD konsumen SPR #{$spr->nomor_display} direset · {$customer} — {$sebab}");
    }

    /**
     * Keuangan tempel e-Materai (finalisasi SPR).
     */
    public static function materaiStamped(Spr $spr): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('materai.stamped')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'nilai' => (float) $spr->total_harga,
            ])
            ->log("e-Materai SPR #{$spr->nomor_display} ditempel · {$customer}");
    }

    public static function utjVerified(Spr $spr): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';
        $nominalFmt = 'Rp '.number_format((float) $spr->utj_nominal, 0, ',', '.');

        activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('utj.verified')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'nominal' => (float) $spr->utj_nominal,
            ])
            ->log("UTJ SPR #{$spr->nomor_display} diverifikasi · {$nominalFmt}");
    }

    public static function realisasiCreated(SprRealisasiPembayaran $realisasi): void
    {
        $spr = $realisasi->spr;
        $customer = $spr?->prospectCustomer?->nama_lengkap ?? '—';
        $nominalFmt = 'Rp '.number_format((float) $realisasi->jumlah, 0, ',', '.');
        $jenis = $realisasi->labelSingkat();

        activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($realisasi)
            ->event('realisasi.created')
            ->withProperties([
                'nomor_kwitansi' => $realisasi->nomor_kwitansi,
                'nomor_spr' => $spr?->nomor_spr,
                'customer' => $customer,
                'jenis' => $realisasi->jenis,
                'jumlah' => (float) $realisasi->jumlah,
            ])
            ->log("Realisasi {$jenis} · {$customer} · {$nominalFmt}");
    }

    /**
     * Realisasi pembayaran di-edit (biasanya koreksi typo nominal / tanggal).
     * Old values disimpan di properties supaya bisa di-audit siapa ubah apa dari nilai berapa.
     *
     * @param  array{tanggal_bayar: ?string, jumlah: float, metode: ?string, bank?: ?string, keterangan: ?string}  $old
     */
    public static function realisasiUpdated(SprRealisasiPembayaran $realisasi, array $old): void
    {
        $realisasi->loadMissing('spr.prospectCustomer');
        $realisasi->load('bank');
        $spr = $realisasi->spr;
        $customer = $spr?->prospectCustomer?->nama_lengkap ?? '—';
        $nominalBaru = 'Rp '.number_format((float) $realisasi->jumlah, 0, ',', '.');
        $nominalLama = 'Rp '.number_format((float) $old['jumlah'], 0, ',', '.');
        $jenis = $realisasi->labelSingkat();

        activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($realisasi)
            ->event('realisasi.updated')
            ->withProperties([
                'nomor_kwitansi' => $realisasi->nomor_kwitansi,
                'nomor_spr' => $spr?->nomor_spr,
                'customer' => $customer,
                'jenis' => $realisasi->jenis,
                'old' => $old,
                'new' => [
                    'tanggal_bayar' => $realisasi->tanggal_bayar?->format('Y-m-d'),
                    'jumlah' => (float) $realisasi->jumlah,
                    'metode' => $realisasi->metode,
                    'bank' => $realisasi->bank?->nama,
                    'keterangan' => $realisasi->keterangan,
                ],
            ])
            ->log("Edit realisasi {$jenis} · kwitansi {$realisasi->nomor_kwitansi} · {$customer} · {$nominalLama} → {$nominalBaru}");
    }

    /**
     * Realisasi pembayaran dihapus — biasanya salah input yang terlanjur tersimpan.
     *
     * Seluruh isi barisnya disimpan di properties, bukan sekadar id-nya: setelah baris
     * itu hilang dari tabel, log ini satu-satunya jejak yang tersisa untuk menjawab
     * "uang berapa yang dulu tercatat di kwitansi ini, dan siapa yang menghapusnya".
     */
    public static function realisasiDeleted(SprRealisasiPembayaran $realisasi, ?string $alasan = null): void
    {
        $realisasi->loadMissing('spr.prospectCustomer');
        $spr = $realisasi->spr;
        $customer = $spr?->prospectCustomer?->nama_lengkap ?? '—';
        $nominalFmt = 'Rp '.number_format((float) $realisasi->jumlah, 0, ',', '.');
        $jenis = $realisasi->labelSingkat();

        activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($realisasi)
            ->event('realisasi.deleted')
            ->withProperties([
                'nomor_kwitansi' => $realisasi->nomor_kwitansi,
                'nomor_spr' => $spr?->nomor_spr,
                'customer' => $customer,
                'jenis' => $realisasi->jenis,
                'alasan' => $alasan,
                'dihapus' => [
                    'tanggal_bayar' => $realisasi->tanggal_bayar?->format('Y-m-d'),
                    'jumlah' => (float) $realisasi->jumlah,
                    'metode' => $realisasi->metode,
                    'keterangan' => $realisasi->keterangan,
                ],
            ])
            ->log("Hapus realisasi {$jenis} · kwitansi {$realisasi->nomor_kwitansi} · {$customer} · {$nominalFmt}".($alasan ? " · alasan: {$alasan}" : ''));
    }

    public static function refundProcessed(Spr $spr, float $jumlah): void
    {
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';
        $nominalFmt = 'Rp '.number_format($jumlah, 0, ',', '.');

        activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('refund.processed')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'customer' => $customer,
                'jumlah' => $jumlah,
            ])
            ->log("Refund SPR #{$spr->nomor_display} · {$customer} · {$nominalFmt}");
    }

    public static function unitCreated(Rumah $rumah): void
    {
        $rumah->loadMissing('proyek', 'tipeRumah');
        $unit = $rumah->kode_unit;

        activity('unit')
            ->causedBy(self::causer())
            ->performedOn($rumah)
            ->event('unit.created')
            ->withProperties([
                'unit' => $unit,
                'proyek' => $rumah->proyek?->nama_proyek,
                'tipe' => $rumah->tipeRumah?->tipe,
                'status' => $rumah->status,
            ])
            ->log("Unit baru {$unit} ditambahkan · {$rumah->proyek?->nama_proyek}");
    }

    public static function unitUpdated(Rumah $rumah, array $changes): void
    {
        $rumah->loadMissing('proyek');
        $unit = $rumah->kode_unit;

        activity('unit')
            ->causedBy(self::causer())
            ->performedOn($rumah)
            ->event('unit.updated')
            ->withProperties([
                'unit' => $unit,
                'proyek' => $rumah->proyek?->nama_proyek,
                'changes' => $changes,
            ])
            ->log("Unit {$unit} diubah · ".implode(', ', array_keys($changes)));
    }

    /**
     * Status unit berpindah. `$manual` membedakan perubahan tangan di Master Rumah
     * dari yang terjadi karena alur transaksi (booking, SPR, job pelepasan).
     */
    public static function unitStatusChanged(Rumah $rumah, string $from, string $to, ?string $sebab = null, bool $manual = false): void
    {
        $rumah->loadMissing('proyek');
        $unit = $rumah->kode_unit;
        $dari = self::STATUS_UNIT[$from] ?? $from;
        $ke = self::STATUS_UNIT[$to] ?? $to;

        activity('unit')
            ->causedBy(self::causer())
            ->performedOn($rumah)
            ->event('unit.status_changed')
            ->withProperties([
                'unit' => $unit,
                'proyek' => $rumah->proyek?->nama_proyek,
                'from' => $from,
                'to' => $to,
                'sebab' => $sebab,
                'sumber' => $manual ? 'manual' : 'otomatis',
            ])
            ->log("Unit {$unit} · {$dari} → {$ke}".($sebab ? " · {$sebab}" : ''));
    }

    /** Penambahan unit sekaligus dari Master Rumah — dicatat sekali, bukan per unit. */
    public static function unitDibuatMassal(string $proyek, string $blok, int $jumlah, string $status): void
    {
        activity('unit')
            ->causedBy(self::causer())
            ->event('unit.created')
            ->withProperties([
                'proyek' => $proyek,
                'blok' => $blok,
                'jumlah' => $jumlah,
                'status' => $status,
            ])
            ->log("{$jumlah} unit baru di blok {$blok} ditambahkan · {$proyek}");
    }

    public static function tipeRumahCreated(TipeRumah $tipe): void
    {
        $tipe->loadMissing('proyek');
        $label = trim(($tipe->tipe ?? '').' '.($tipe->nama_tipe ?? ''));

        activity('tipe_rumah')
            ->causedBy(self::causer())
            ->performedOn($tipe)
            ->event('tipe.created')
            ->withProperties([
                'tipe' => $tipe->tipe,
                'nama_tipe' => $tipe->nama_tipe,
                'proyek' => $tipe->proyek?->nama_proyek,
                'harga_jual' => (float) $tipe->harga_jual,
                'harga_all_in' => (float) $tipe->harga_all_in,
            ])
            ->log("Tipe rumah baru {$label} ditambahkan · {$tipe->proyek?->nama_proyek}");
    }

    public static function tipeRumahUpdated(TipeRumah $tipe, array $changes): void
    {
        $tipe->loadMissing('proyek');
        $label = trim(($tipe->tipe ?? '').' '.($tipe->nama_tipe ?? ''));

        activity('tipe_rumah')
            ->causedBy(self::causer())
            ->performedOn($tipe)
            ->event('tipe.updated')
            ->withProperties([
                'tipe' => $tipe->tipe,
                'nama_tipe' => $tipe->nama_tipe,
                'proyek' => $tipe->proyek?->nama_proyek,
                'changes' => $changes,
            ])
            ->log("Tipe rumah {$label} diubah");
    }

    public static function tipeRumahDeleted(TipeRumah $tipe): void
    {
        $label = trim(($tipe->tipe ?? '').' '.($tipe->nama_tipe ?? ''));

        activity('tipe_rumah')
            ->causedBy(self::causer())
            ->performedOn($tipe)
            ->event('tipe.deleted')
            ->withProperties([
                'tipe' => $tipe->tipe,
                'nama_tipe' => $tipe->nama_tipe,
            ])
            ->log("Tipe rumah {$label} dihapus");
    }

    // ── Legal: pecah sertifikat ───────────────────────────────────────────
    //
    // Yang dicatat di sini sengaja hanya kejadian yang tidak bisa dibaca ulang
    // dari datanya sendiri. Tanggal pengajuan dan tanggal serah terima sudah
    // tersimpan lengkap beserta pencatatnya di tabel masing-masing, jadi
    // riwayat per unit menurunkannya dari sana — bukan dari log ini.
    //
    // Yang tidak bisa diturunkan: kapan nomor sertifikat diisi, apa saja yang
    // pernah dikoreksi sesudahnya, dan penyerahan yang dibatalkan. Kolom
    // `updated_at` tidak menjawabnya karena ikut tertimpa saat sertifikatnya
    // diserahkan ke bank, dan pembatalan menghapus jejak relasinya.

    /** Satu berkas pengajuan ke BPN — dicatat sekali, bukan per unit. */
    public static function sertifikatDiajukan(SertifikatPengajuan $pengajuan, int $jumlahUnit): void
    {
        $pengajuan->loadMissing('proyek');
        $lingkup = $pengajuan->metode === 'blok' && $pengajuan->blok
            ? "blok {$pengajuan->blok}"
            : "{$jumlahUnit} unit";

        activity('legal')
            ->causedBy(self::causer())
            ->performedOn($pengajuan)
            ->event('sertifikat.diajukan')
            ->withProperties([
                'nomor' => $pengajuan->nomor,
                'proyek' => $pengajuan->proyek?->nama_proyek,
                'metode' => $pengajuan->labelMetode(),
                'blok' => $pengajuan->blok,
                'jumlah_unit' => $jumlahUnit,
            ])
            ->log("Pengajuan {$pengajuan->nomor} · {$lingkup}");
    }

    /** Nomor sertifikat terisi untuk pertama kalinya. Dicatat per unit. */
    public static function sertifikatTerbit(Sertifikat $s): void
    {
        $s->loadMissing('rumah');
        $unit = $s->rumah?->kode_unit;

        activity('legal')
            ->causedBy(self::causer())
            ->performedOn($s)
            ->event('sertifikat.terbit')
            ->withProperties([
                'unit' => $unit,
                'nomor_sertifikat' => $s->nomor_sertifikat,
                'nib' => $s->nib,
                'hgb_induk' => $s->hgb_induk,
                'tanggal_terbit' => $s->tanggal_terbit?->format('Y-m-d'),
                'luas' => $s->luas_sertifikat !== null ? (float) $s->luas_sertifikat : null,
                'berkas' => $s->file_original_name,
            ])
            ->log("Sertifikat unit {$unit} terbit · {$s->nomorTampil()}");
    }

    /** Data sertifikat per unit diimpor sekaligus dari Excel tim legal. */
    public static function dataLegalDiimpor(int $jumlahUnit, string $berkas): void
    {
        activity('legal')
            ->causedBy(self::causer())
            ->event('legal.diimpor')
            ->withProperties(['jumlah_unit' => $jumlahUnit, 'berkas' => $berkas])
            ->log("Data sertifikat {$jumlahUnit} unit diimpor dari {$berkas}");
    }

    /**
     * Koreksi data sertifikat yang sudah pernah diisi.
     *
     * Kuncinya sudah berupa label siap tampil, bukan nama kolom: riwayatnya
     * dibaca Legal, dan nama teknis tidak boleh bocor ke layar.
     *
     * @param  array<string, array{0: ?string, 1: ?string}>  $perubahan  label => [lama, baru]
     */
    public static function sertifikatDiperbarui(Sertifikat $s, array $perubahan): void
    {
        if ($perubahan === []) {
            return;
        }

        $s->loadMissing('rumah');
        $unit = $s->rumah?->kode_unit;

        activity('legal')
            ->causedBy(self::causer())
            ->performedOn($s)
            ->event('sertifikat.diperbarui')
            ->withProperties([
                'unit' => $unit,
                'nomor_sertifikat' => $s->nomor_sertifikat,
                'perubahan' => $perubahan,
            ])
            ->log("Data sertifikat unit {$unit} dikoreksi · ".implode(', ', array_keys($perubahan)));
    }

    /** Satu berkas serah terima ke bank — dicatat sekali, bukan per unit. */
    public static function sertifikatKeBank(SertifikatSerahTerima $serah, int $jumlah): void
    {
        $serah->loadMissing('proyek');

        activity('legal')
            ->causedBy(self::causer())
            ->performedOn($serah)
            ->event('sertifikat.ke_bank')
            ->withProperties([
                'proyek' => $serah->proyek?->nama_proyek,
                'tanggal' => $serah->tanggal?->format('Y-m-d'),
                'jumlah_sertifikat' => $jumlah,
                'berkas' => $serah->file_original_name,
            ])
            ->log("{$jumlah} sertifikat diserahkan ke bank · ".($serah->tanggal?->format('d/m/Y') ?? '—'));
    }

    /**
     * Penyerahan dibatalkan — sertifikatnya kembali berstatus Terbit.
     *
     * Dicatat pada tiap sertifikatnya, bukan pada berkas serah terimanya:
     * berkas itu ikut terhapus, dan setelahnya tidak ada apa pun di baris
     * sertifikat yang menunjukkan ia pernah tercatat di bank.
     *
     * @param  iterable<Sertifikat>  $daftar
     */
    public static function sertifikatBastDibatalkan(iterable $daftar, ?string $tanggalSerah, ?string $alasan = null): void
    {
        $causer = self::causer();

        foreach ($daftar as $s) {
            $s->loadMissing('rumah');
            $unit = $s->rumah?->kode_unit;

            activity('legal')
                ->causedBy($causer)
                ->performedOn($s)
                ->event('sertifikat.bast_dibatalkan')
                ->withProperties([
                    'unit' => $unit,
                    'nomor_sertifikat' => $s->nomor_sertifikat,
                    'tanggal_serah' => $tanggalSerah,
                    'alasan' => $alasan,
                ])
                ->log("Serah terima unit {$unit} ke bank dibatalkan".($alasan ? " · alasan: {$alasan}" : ''));
        }
    }

    // ── Keuangan: biaya tambahan unit ─────────────────────────────────────

    /**
     * @param  'dibayar'|'dikoreksi'|'dihapus'  $aksi
     * @param  array<string, array{0: ?string, 1: ?string}>  $perubahan  label => [lama, baru], hanya untuk koreksi
     */
    public static function biayaTambahan(BiayaTambahanRealisasi $r, string $aksi, array $perubahan = []): void
    {
        if ($aksi === 'dikoreksi' && $perubahan === []) {
            return;
        }

        $r->loadMissing('rumah', 'spr.prospectCustomer');
        $unit = $r->rumah?->kode_unit;
        $customer = $r->spr?->prospectCustomer?->nama_lengkap ?? '—';
        $nominal = 'Rp '.number_format((float) $r->jumlah, 0, ',', '.');

        $log = activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($r);

        match ($aksi) {
            'dibayar' => $log->event('biaya_tambahan.dibayar'),
            'dikoreksi' => $log->event('biaya_tambahan.dikoreksi'),
            'dihapus' => $log->event('biaya_tambahan.dihapus'),
        };

        $log
            ->withProperties([
                'unit' => $unit,
                'customer' => $customer,
                'nomor_kuitansi' => $r->nomor_kuitansi,
                'jumlah' => (float) $r->jumlah,
                'nilai' => $aksi === 'dibayar' ? (float) $r->jumlah : 0,
                'perubahan' => $perubahan ?: null,
            ])
            ->log(match ($aksi) {
                'dibayar' => "Biaya tambahan unit {$unit} dibayar · {$customer} · kuitansi {$r->nomor_kuitansi}",
                'dikoreksi' => "Biaya tambahan unit {$unit} dikoreksi · kuitansi {$r->nomor_kuitansi} · ".implode(', ', array_keys($perubahan)),
                default => "Biaya tambahan unit {$unit} dihapus · kuitansi {$r->nomor_kuitansi} · {$nominal}",
            });
    }

    /** Semua pembayaran biaya tambahan satu SPR batal direfund sekaligus. */
    public static function biayaTambahanDirefund(Spr $spr, int $jumlahKuitansi, float $total): void
    {
        $spr->loadMissing('rumah', 'prospectCustomer');
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        activity('keuangan')
            ->causedBy(self::causer())
            ->performedOn($spr)
            ->event('biaya_tambahan.direfund')
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'unit' => $spr->rumah?->kode_unit,
                'customer' => $customer,
                'jumlah_kuitansi' => $jumlahKuitansi,
                'jumlah' => $total,
            ])
            ->log("Biaya tambahan SPR #{$spr->nomor_display} direfund · {$customer} · Rp ".number_format($total, 0, ',', '.'));
    }

    // ── Pemberkasan KPR ───────────────────────────────────────────────────

    /**
     * Satu tahap pemberkasan diisi atau dikoreksi. Tidak dicatat kalau isinya tidak berubah.
     *
     * @param  'bank'|'berkas'|'wawancara'|'sp3k'|'lpa'|'npwp'  $tahap
     * @param  array<string, array{0: ?string, 1: ?string}>  $perubahan  label => [lama, baru]
     */
    public static function pemberkasan(Spr $spr, string $tahap, array $perubahan): void
    {
        if ($perubahan === []) {
            return;
        }

        $spr->loadMissing('rumah', 'prospectCustomer');
        $customer = $spr->prospectCustomer?->nama_lengkap ?? '—';

        $log = activity('kpr')
            ->causedBy(self::causer())
            ->performedOn($spr);

        match ($tahap) {
            'bank' => $log->event('pemberkasan.bank'),
            'berkas' => $log->event('pemberkasan.berkas'),
            'wawancara' => $log->event('pemberkasan.wawancara'),
            'sp3k' => $log->event('pemberkasan.sp3k'),
            'lpa' => $log->event('pemberkasan.lpa'),
            'npwp' => $log->event('pemberkasan.npwp'),
        };

        $log
            ->withProperties([
                'nomor_spr' => $spr->nomor_spr,
                'unit' => $spr->rumah?->kode_unit,
                'customer' => $customer,
                'perubahan' => $perubahan,
            ])
            ->log(self::labelFor("pemberkasan.{$tahap}")." · SPR #{$spr->nomor_display} · {$customer}");
    }

    public static function rencanaAkadDibuat(RencanaAkad $rencana): void
    {
        $rencana->loadMissing('proyek');

        activity('kpr')
            ->causedBy(self::causer())
            ->performedOn($rencana)
            ->event('rencana_akad.dibuat')
            ->withProperties([
                'nomor' => $rencana->nomor,
                'proyek' => $rencana->proyek?->nama_proyek,
                'tanggal_rencana' => $rencana->tanggal_rencana?->format('Y-m-d'),
            ])
            ->log("Rencana akad {$rencana->nomor} dibuat · ".($rencana->tanggal_rencana?->format('d/m/Y') ?? '—'));
    }

    public static function rencanaAkadStatus(RencanaAkad $rencana, string $dari, string $ke, ?string $alasan = null): void
    {
        $label = fn (string $s) => RencanaAkad::LABEL_STATUS[$s] ?? $s;

        $log = activity('kpr')
            ->causedBy(self::causer())
            ->performedOn($rencana);

        match ($ke) {
            'draft' => $log->event('rencana_akad.dikembalikan'),
            'diajukan' => $log->event('rencana_akad.diajukan'),
            'diketahui' => $log->event('rencana_akad.diketahui'),
            'fix' => $log->event('rencana_akad.fix'),
            'batal' => $log->event('rencana_akad.batal'),
        };

        $log
            ->withProperties([
                'nomor' => $rencana->nomor,
                'from' => $dari,
                'to' => $ke,
                'jumlah_unit' => $rencana->unit()->where('status', '!=', 'batal')->count(),
                'alasan' => $alasan,
            ])
            ->log("Rencana akad {$rencana->nomor} · {$label($dari)} → {$label($ke)}".($alasan ? " · alasan: {$alasan}" : ''));
    }

    // ── Akunting ──────────────────────────────────────────────────────────

    /** @param  'dibuat'|'diubah'|'diposting'|'dibalik'|'dihapus'  $aksi */
    public static function jurnal(Jurnal $jurnal, string $aksi, ?string $catatan = null): void
    {
        $kata = ['dibuat' => 'dibuat', 'diubah' => 'diubah', 'diposting' => 'diposting', 'dibalik' => 'dibalik (reversal)', 'dihapus' => 'dihapus'];

        $log = activity('akunting')
            ->causedBy(self::causer())
            ->performedOn($jurnal);

        match ($aksi) {
            'dibuat' => $log->event('jurnal.dibuat'),
            'diubah' => $log->event('jurnal.diubah'),
            'diposting' => $log->event('jurnal.diposting'),
            'dibalik' => $log->event('jurnal.dibalik'),
            'dihapus' => $log->event('jurnal.dihapus'),
        };

        $log
            ->withProperties([
                'no_bukti' => $jurnal->no_bukti,
                'tanggal' => $jurnal->tanggal?->format('Y-m-d'),
                'keterangan' => $jurnal->keterangan,
                'nilai' => $jurnal->totalDebet(),
                'catatan' => $catatan,
            ])
            ->log("Jurnal {$jurnal->no_bukti} ".($kata[$aksi] ?? $aksi).($jurnal->keterangan ? ' · '.Str::limit($jurnal->keterangan, 70) : ''));
    }

    /** Import massal dicatat sekali, bukan per baris jurnal. */
    public static function jurnalDiimpor(int $jumlah, string $berkas): void
    {
        activity('akunting')
            ->causedBy(self::causer())
            ->event('jurnal.diimpor')
            ->withProperties(['jumlah' => $jumlah, 'berkas' => $berkas])
            ->log("{$jumlah} jurnal diimpor dari {$berkas}");
    }

    /**
     * Posting sekaligus dicatat sekali, bukan per jurnal; siapa dan kapan memposting
     * tetap tersimpan di tiap jurnal.
     *
     * @param  list<string>  $noBukti
     */
    public static function jurnalDipostingMassal(array $noBukti, float $nilai): void
    {
        activity('akunting')
            ->causedBy(self::causer())
            ->event('jurnal.diposting_massal')
            ->withProperties(['jumlah' => count($noBukti), 'nilai' => $nilai, 'no_bukti' => $noBukti])
            ->log(count($noBukti).' jurnal diposting sekaligus · '.$noBukti[0].(count($noBukti) > 1 ? ' dan '.(count($noBukti) - 1).' lainnya' : ''));
    }

    // ── Pembelian ─────────────────────────────────────────────────────────

    /**
     * Langkah PR, PO, supplier, dan pengaturan pembelian. Dipanggil dari dalam
     * transaksinya, jadi catatan ikut batal kalau langkahnya gagal.
     *
     * Pelaku diambil dari $userId bila ada (layanan menerimanya dari halaman),
     * selain itu dari login aktif; kosong berarti dijalankan sistem, misalnya
     * batal otomatis PO gantung.
     *
     * @param  array<string, mixed>  $properti  'nilai' tampil sebagai rupiah di Monitoring
     */
    public static function pembelian(string $event, string $kalimat, array $properti = [], ?Model $subjek = null, ?int $userId = null): void
    {
        $log = activity('pembelian')
            ->causedBy($userId ? User::find($userId) : self::causer())
            ->withProperties($properti);

        match ($event) {
            'pr.diajukan' => $log->event('pr.diajukan'),
            'pr.disetujui' => $log->event('pr.disetujui'),
            'pr.diteruskan' => $log->event('pr.diteruskan'),
            'pr.dikembalikan' => $log->event('pr.dikembalikan'),
            'pr.ditolak' => $log->event('pr.ditolak'),
            'po.diterbitkan' => $log->event('po.diterbitkan'),
            'po.dibayar' => $log->event('po.dibayar'),
            'po.barang_datang' => $log->event('po.barang_datang'),
            'po.dibatalkan' => $log->event('po.dibatalkan'),
            'po.ditutup' => $log->event('po.ditutup'),
            'po.dikembalikan' => $log->event('po.dikembalikan'),
            'supplier.dibuat' => $log->event('supplier.dibuat'),
            'supplier.diubah' => $log->event('supplier.diubah'),
            'supplier.dihapus' => $log->event('supplier.dihapus'),
            'pengaturan_pembelian.diubah' => $log->event('pengaturan_pembelian.diubah'),
        };

        if ($subjek) {
            $log->performedOn($subjek);
        }

        $log->log($kalimat);
    }

    // ── Akses: user, role, izin ───────────────────────────────────────────

    /** @param  array<string, mixed>  $properti  jangan pernah berisi password */
    public static function akses(string $event, string $kalimat, array $properti = [], ?Model $subjek = null): void
    {
        $log = activity('akses')
            ->causedBy(self::causer())
            ->withProperties($properti);

        match ($event) {
            'user.dibuat' => $log->event('user.dibuat'),
            'user.diubah' => $log->event('user.diubah'),
            'user.diaktifkan' => $log->event('user.diaktifkan'),
            'user.dinonaktifkan' => $log->event('user.dinonaktifkan'),
            'user.sandi_direset' => $log->event('user.sandi_direset'),
            'peran.dibuat' => $log->event('peran.dibuat'),
            'peran.diganti_nama' => $log->event('peran.diganti_nama'),
            'peran.dihapus' => $log->event('peran.dihapus'),
            'izin.diberikan' => $log->event('izin.diberikan'),
            'izin.dicabut' => $log->event('izin.dicabut'),
            'notifikasi.diubah' => $log->event('notifikasi.diubah'),
        };

        if ($subjek) {
            $log->performedOn($subjek);
        }

        $log->log($kalimat);
    }

    /**
     * Resolve causer dari guard aktif. Prioritas: web (admin/keuangan/PM/direktur) → sales (DBOS).
     *
     * Alasan web dulu: sebagian besar business event (approve SPR, verifikasi UTJ, tempel materai)
     * dilakukan user web. Kalau dev/tester login ganda (Ana sales + Uli finance di browser sama),
     * jangan sampai event Keuangan tercatat atas nama sales.
     */
    /**
     * Login ERP/DBOS berhasil — saluran Monitoring › Login (audit keamanan R2, 27 Des 2026).
     * Sandi tidak pernah dicatat.
     */
    public static function loginBerhasil(Model $pengguna, string $guard): void
    {
        activity('login')
            ->causedBy($pengguna)
            ->performedOn($pengguna)
            ->event('login.berhasil')
            ->withProperties(self::jejakLogin($guard, null))
            ->log('Masuk '.self::aplikasiLogin($guard).' · '.self::namaPengguna($pengguna));
    }

    /** Login gagal: sandi salah, akun nonaktif, atau username yang tidak terdaftar. */
    public static function loginGagal(?Model $pengguna, string $username, string $guard): void
    {
        $log = activity('login')
            ->event('login.gagal')
            ->withProperties(self::jejakLogin($guard, $username) + ['akun_terdaftar' => $pengguna !== null]);

        if ($pengguna) {
            $log->causedBy($pengguna)->performedOn($pengguna);
        }

        $log->log('Gagal masuk '.self::aplikasiLogin($guard).' · '.($pengguna
            ? self::namaPengguna($pengguna)
            : 'username "'.Str::limit($username, 40).'" tidak terdaftar'));
    }

    /** Batas percobaan login tercapai. Dicatat sekali per username per menit supaya serangan tidak membanjiri Monitoring. */
    public static function loginDikunci(string $username, string $guard): void
    {
        if (! Cache::add('login-dikunci:'.$guard.':'.Str::lower($username).'|'.request()->ip(), true, 60)) {
            return;
        }

        activity('login')
            ->event('login.dikunci')
            ->withProperties(self::jejakLogin($guard, $username))
            ->log('Login '.self::aplikasiLogin($guard).' dikunci sementara · terlalu banyak percobaan untuk "'.Str::limit($username, 40).'"');
    }

    /** @return array{aplikasi: string, username: ?string, ip: ?string, perangkat: string} */
    private static function jejakLogin(string $guard, ?string $username): array
    {
        return [
            'aplikasi' => self::aplikasiLogin($guard),
            'username' => $username === null ? null : Str::limit($username, 100, ''),
            'ip' => request()->ip(),
            'perangkat' => Str::limit((string) request()->userAgent(), 200, ''),
        ];
    }

    private static function aplikasiLogin(string $guard): string
    {
        return $guard === 'sales' ? 'DBOS' : 'ERP';
    }

    private static function namaPengguna(Model $pengguna): string
    {
        return (string) ($pengguna->name ?? $pengguna->nama ?? '—');
    }

    private static function causer()
    {
        if (Auth::guard('web')->check()) {
            return Auth::guard('web')->user();
        }
        if (Auth::guard('sales')->check()) {
            return Auth::guard('sales')->user();
        }

        return null;
    }
}
