<?php

namespace App\Services;

use App\Models\Master\Rumah;
use App\Models\Master\Spr;
use App\Models\Matrix\MatrixUnit;
use Illuminate\Support\Collection;

/**
 * Menyusun baris Matrix langsung dari data sistem, tanpa berkas Excel Admin KPR.
 *
 * Satu baris per unit: unit yang punya SPR berjalan (approved/akad) beserta unit
 * siap jual sebagai STOK. Status dibaca dari yang terjauh — akad, tunai, SP3K,
 * wawancara, berkas lengkap, lalu berkas belum lengkap. Progres, LOT, dan subcon masih diisi dari
 * unggahan Matrix lewat data teknik unit, sampai Modul Teknik dipakai.
 *
 * Hasilnya MatrixUnit yang tidak disimpan, supaya tabel laporan Matrix yang sama
 * (x-matrix-tabel) bisa dipakai apa adanya.
 */
class MatrixSistemService
{
    /**
     * Status versi sistem, berurutan seperti kartu di laporan. Tahap pemberkasan
     * tercatat lengkap di sistem, jadi dipecah lebih rinci daripada berkas Matrix.
     */
    public const URUTAN_TAHAP = [
        'TERBIT SP3K',
        'BERKAS BELUM LENGKAP',
        'BL BELUM WAWANCARA',
        'PROSES BANK',
        'STOK',
        'CASH',
        'SUDAH AKAD',
    ];

    /** @return Collection<int, MatrixUnit> */
    public function unit(int $proyekId): Collection
    {
        return Rumah::with([
            'tipeRumah:id,nama_tipe,luas_bangunan,luas_tanah',
            'subcon:id,nama',
            'sertifikat:id,rumah_id,nib,pbg_nomor',
            'sprAktif',
            'sprAktif.prospectCustomer:id,nama_lengkap,sumber',
            'sprAktif.sales:id,nama',
            'sprAktif.pemberkasan',
            'sprAktif.realisasiPembayaran',
            'sprAktif.promoPenjualan:id,nama',
            'sprAktif.daftarPromo.promoPenjualan:id,nama',
            'biayaTambahanRealisasi',
        ])
            ->where('proyek_id', $proyekId)
            ->get()
            ->filter(fn (Rumah $r) => $r->sprAktif || $r->status === 'available')
            ->map(fn (Rumah $r) => $this->baris($r))
            ->sortBy(fn (MatrixUnit $u) => [
                array_search($u->kategori, array_keys(MatrixUnit::LABEL_KATEGORI), true),
                array_search($u->seksi, self::URUTAN_TAHAP, true),
                $u->blok,
                (int) $u->nomor_unit,
            ])
            ->values()
            ->each(fn (MatrixUnit $u, int $i) => $u->urutan = $i + 1);
    }

    private function baris(Rumah $r): MatrixUnit
    {
        $spr = $r->sprAktif;
        $p = $spr?->pemberkasan;
        $tipe = $r->tipeRumah;
        $umTarget = $spr ? $spr->umKonsumen() : 0.0;
        $bayar = $spr?->realisasiPembayaran->whereIn('jenis', ['bf', 'um']);
        $umMasuk = (float) ($bayar?->sum('jumlah') ?? 0);
        // Biaya tambahan unit ikut dijabarkan (17 Des 2026): % dan sisa dihitung dari UM + biaya
        // tambahan, supaya biaya tambahan yang disetor bersama UM tidak terbaca sebagai lebih bayar.
        $btNominal = $spr ? (float) $r->biaya_tambahan : 0.0;
        $btMasuk = $spr ? (float) $r->biayaTambahanRealisasi->where('is_refunded', false)->sum('jumlah') : 0.0;
        $kewajiban = $umTarget + $btNominal;
        $masuk = $umMasuk + $btMasuk;

        return new MatrixUnit([
            'kategori' => $this->kategori($r, $spr),
            'seksi' => $this->seksi($spr),
            'nama' => (string) ($spr?->prospectCustomer?->nama_lengkap ?? ''),
            'blok' => $r->blok,
            'nomor_unit' => str_pad((string) (int) $r->nomor_unit, 2, '0', STR_PAD_LEFT),
            'sales' => $spr?->sales?->nama,
            'sumber' => $spr?->prospectCustomer?->sumber,
            'promo' => $spr?->namaPromo(),
            'tanggal' => $spr?->tanggal_spr,
            'luas_bangunan' => $tipe?->luas_bangunan,
            'luas_tanah' => $tipe?->luas_tanah,
            'tipe' => $tipe?->nama_tipe ? strtoupper($tipe->nama_tipe) : null,
            'lot' => $r->lot !== null ? (string) $r->lot : null,
            'subcon' => $r->subcon?->nama,
            'progres' => $r->progres_fisik,
            'total_harga_jual' => (float) ($spr?->total_harga ?? 0),
            'kpr' => (float) ($spr?->nilai_kpr ?? 0),
            'sbum' => (float) ($spr?->sbum ?? 0),
            'total_um' => $umTarget,
            'biaya_tambahan' => $btNominal,
            'bt_masuk' => $btMasuk,
            'tgl_bayar_terakhir' => $bayar?->max('tanggal_bayar'),
            'akumulasi_um' => $umMasuk,
            'persen_um' => $kewajiban > 0 ? round($masuk / $kewajiban, 4) : null,
            'sisa_um' => $spr ? $kewajiban - $masuk : 0,
            'bm' => $p?->bm_tanggal,
            'wcr' => $p?->wcr_tanggal,
            'sp3k' => $p?->sp3k_tanggal,
            'exp_sp3k' => $p?->sp3k_expired,
            'lpa' => $p?->lpa_tanggal,
            'rencana_akad' => $p?->rencana_akad_tanggal,
            'bank_ko' => $p?->bank_kode,
            'legal_imb' => $r->sertifikat?->pbg_nomor,
            'legal_hgb' => $r->sertifikat?->nib,
            'keterangan' => $p?->catatan,
        ]);
    }

    /** Sheet asal di berkas Matrix: Akad, Non Lot (belum masuk LOT), atau Mikro/Makro menurut progres. */
    private function kategori(Rumah $r, ?Spr $spr): string
    {
        $progres = (float) $r->progres_fisik;

        return match (true) {
            $spr?->status === 'akad' => 'akad',
            $r->lot === null => 'non_lot',
            $progres >= 100 => 'mikro',
            $progres >= 50 => 'makro_a',
            default => 'makro_b',
        };
    }

    /** Status dibaca dari tahap paling jauh yang sudah dicapai. Dipakai juga Siteplan. */
    public function seksi(?Spr $spr): string
    {
        $p = $spr?->pemberkasan;

        return match (true) {
            $spr === null => 'STOK',
            $spr->status === 'akad' => 'SUDAH AKAD',
            $spr->jenis_pembayaran !== 'kpr' => 'CASH',
            (bool) $p?->sp3k_tanggal => 'TERBIT SP3K',
            (bool) $p?->wcr_tanggal => 'PROSES BANK',
            (bool) $p?->bm_tanggal => 'BL BELUM WAWANCARA',
            default => 'BERKAS BELUM LENGKAP',
        };
    }
}
