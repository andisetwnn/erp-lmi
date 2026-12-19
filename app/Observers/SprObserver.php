<?php

namespace App\Observers;

use App\Models\Master\Rumah;
use App\Models\Master\Spr;
use App\Models\Master\SprPromo;

class SprObserver
{
    /**
     * SPR yang lahir dengan promo (dipasang otomatis di form SPR DBOS) dicatat juga di
     * daftar promonya, supaya promo susulan berikutnya bisa ditambahkan di sampingnya.
     */
    public function created(Spr $spr): void
    {
        if (! $spr->promo_penjualan_id) {
            return;
        }

        SprPromo::firstOrCreate(
            ['spr_id' => $spr->id, 'promo_penjualan_id' => $spr->promo_penjualan_id],
            [
                'potongan_utj' => (float) $spr->promo_potongan_utj,
                'potongan_um' => (float) $spr->promo_potongan_um,
                'syarat_terpenuhi' => $spr->promo_syarat_terpenuhi,
                'alasan' => $spr->promo_alasan,
                'oleh_user_id' => $spr->promo_oleh_user_id,
            ],
        );
    }

    /**
     * Status SPR yang mengunci unit. Akad adalah kelanjutan dari approved — unit yang
     * sudah akad justru paling tidak boleh muncul sebagai tersedia.
     */
    private const STATUS_MENGUNCI = ['approved', 'akad'];

    /**
     * Sinkronkan rumah.status mengikuti status SPR.
     * - approved / akad            → rumah 'terjual'
     * - approved → akad            → tetap 'terjual' (dua-duanya mengunci)
     * - apa pun → cancelled        → rumah 'available' (unit benar-benar dilepas)
     * - mengunci → rejected/draft  → rumah 'booking' (booking masih aktif, bisa re-submit)
     */
    public function saved(Spr $spr): void
    {
        // SPR baru dibuat langsung dalam status mengunci (mis. import historis)
        if ($spr->wasRecentlyCreated && ! $spr->wasChanged('status')) {
            if ($this->mengunci($spr->status)) {
                $this->lockRumah($spr);
            }

            return;
        }

        if (! $spr->wasChanged('status')) {
            return;
        }

        $baru = $spr->status;
        $lama = $spr->getOriginal('status');

        if ($this->mengunci($baru) && ! $this->mengunci($lama)) {
            $this->lockRumah($spr);
        } elseif ($baru === 'cancelled') {
            // Pembatalan: unit dilepas total, termasuk SPR yang UTJ-nya belum dikonfirmasi.
            // Booking-nya sudah 'sukses', jadi job pelepasan tidak akan menyentuhnya.
            $this->releaseRumah($spr);
        } elseif ($this->mengunci($lama) && ! $this->mengunci($baru)) {
            // Reject / revert: kembali ke booking
            $this->unlockRumah($spr);
        }

        // approved → akad: dua-duanya mengunci, unit sengaja tidak disentuh
    }

    private function mengunci(?string $status): bool
    {
        return in_array($status, self::STATUS_MENGUNCI, true);
    }

    private function lockRumah(Spr $spr): void
    {
        $kata = $spr->status === 'akad' ? 'akad' : 'disetujui';

        Rumah::ubahStatus($spr->rumah_id, 'terjual', "SPR #{$spr->nomor_display} {$kata}");
    }

    private function unlockRumah(Spr $spr): void
    {
        Rumah::ubahStatus($spr->rumah_id, 'booking', "SPR #{$spr->nomor_display} kembali {$spr->status}", ['terjual']);
    }

    private function releaseRumah(Spr $spr): void
    {
        // Unit yang sudah dipegang SPR lain (mis. hasil pindah/tukar unit) tidak boleh ikut lepas.
        $masihDipegang = Spr::where('rumah_id', $spr->rumah_id)
            ->whereKeyNot($spr->id)
            ->whereIn('status', ['submitted', 'approved', 'akad'])
            ->exists();

        if ($masihDipegang) {
            return;
        }

        Rumah::ubahStatus($spr->rumah_id, 'available', "SPR #{$spr->nomor_display} dibatalkan", ['terjual', 'booking']);
    }
}
