<?php

namespace App\Models\Master;

use App\Models\User;
use App\Support\BankPengirim;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SprRealisasiPembayaran extends Model
{
    protected $table = 'spr_realisasi_pembayaran';

    public const JENIS_OPTIONS = [
        'bf' => 'UTJ (Booking Fee)',
        'um' => 'Uang Muka (UM)',
        'sbum' => 'SBUM (Subsidi)',
        'kpr' => 'Pencairan KPR',
    ];

    /**
     * Biaya Pinalti konsumen (10 Des 2026), dicatat Admin Sales di detail SPR.
     *
     * Disimpan di tabel ini supaya nomor kuitansinya ikut seri kuitansi UM dan
     * ikut pindah bersama SPR saat konsumen pindah unit. Bukan bagian dari UM:
     * setiap hitungan UTJ/UM menyaring jenis 'bf'/'um' sendiri.
     */
    public const JENIS_PINALTI = [
        'ganti_nama' => 'Biaya Ganti Nama',
        'pindah_kavling' => 'Biaya Pindah Kavling',
    ];

    protected $fillable = [
        'spr_id',
        'switching_id',
        'jenis',
        'tanggal_bayar',
        'jumlah',
        'nomor_kwitansi',
        'metode',
        'bank_id',
        'keterangan',
        'input_by_user_id',
    ];

    protected $casts = [
        'tanggal_bayar' => 'date',
        'jumlah' => 'decimal:2',
    ];

    /** Bank pengirim konsumen (sejak 24 Des 2026). */
    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    /** "Bank Transfer · BCA", "Tunai". */
    public function labelMetode(): string
    {
        return BankPengirim::labelMetode($this->metode, BankPengirim::singkat($this->bank?->nama));
    }

    public function spr(): BelongsTo
    {
        return $this->belongsTo(Spr::class);
    }

    /** Label pendek untuk daftar, laporan, dan log: "UTJ", "UM", "GANTI NAMA", dst. */
    public function labelSingkat(): string
    {
        return match ($this->jenis) {
            'bf' => 'UTJ',
            'refund_pindah' => 'REFUND',
            'ganti_nama' => 'GANTI NAMA',
            'pindah_kavling' => 'PINDAH KAVLING',
            default => strtoupper((string) $this->jenis),
        };
    }

    public function switching(): BelongsTo
    {
        return $this->belongsTo(SprSwitching::class, 'switching_id');
    }

    public function inputBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'input_by_user_id');
    }

    /**
     * Urutan pembayaran ini di antara pembayaran sejenis pada SPR yang sama,
     * menurut tanggal bayar — dipakai kuitansi untuk "UM ke-5".
     */
    public function urutanSejenis(): int
    {
        return static::where('spr_id', $this->spr_id)
            ->where('jenis', $this->jenis)
            ->where(fn ($q) => $q->where('tanggal_bayar', '<', $this->tanggal_bayar)
                ->orWhere(fn ($q) => $q->where('tanggal_bayar', $this->tanggal_bayar)->where('id', '<=', $this->id)))
            ->count();
    }

    /**
     * Pembayaran UM inilah yang melunasi uang muka: sebelum pembayaran ini UTJ + UM
     * yang masuk belum mencapai kewajiban UM konsumen, sesudahnya sudah.
     *
     * Kewajibannya `Spr::umKonsumen()` (UM di SPR dikurangi potongan promo), dan
     * urutannya mengikuti `urutanSejenis()`: tanggal bayar, lalu id.
     */
    public function adalahPelunasanUm(): bool
    {
        if ($this->jenis !== 'um' || ! $this->spr) {
            return false;
        }

        $kewajiban = $this->spr->umKonsumen();
        $sampaiIni = (float) static::where('spr_id', $this->spr_id)
            ->whereIn('jenis', ['bf', 'um'])
            ->where(fn ($q) => $q->where('tanggal_bayar', '<', $this->tanggal_bayar)
                ->orWhere(fn ($q) => $q->where('tanggal_bayar', $this->tanggal_bayar)->where('id', '<=', $this->id)))
            ->sum('jumlah');

        return $kewajiban > 0
            && $sampaiIni >= $kewajiban
            && $sampaiIni - (float) $this->jumlah < $kewajiban;
    }

    /**
     * Generate nomor kuitansi berikutnya (5-digit sequential global).
     *
     * Bisa di-boost dari data legacy lewat env LEGACY_MAX_NOMOR_KWITANSI
     * (lihat config/legacy.php). Nomor baru = max(DB MAX, LEGACY MAX) + 1.
     *
     * Increment-safe pakai pessimistic lock. WAJIB dipanggil di dalam
     * DB::transaction — lock berlaku sampai transaction commit.
     */
    public static function generateNextNomor(): string
    {
        $driver = \DB::connection()->getDriverName();
        // Buku kuitansi UM terpisah dari biaya tambahan — cukup cek tabel sendiri.
        if ($driver === 'mysql') {
            $query = static::whereNotNull('nomor_kwitansi')
                ->where('nomor_kwitansi', 'REGEXP', '^[0-9]+$')
                ->lockForUpdate();
            $last = (int) $query->max(\DB::raw('CAST(nomor_kwitansi AS UNSIGNED)'));
        } else {
            // GLOB bukan operator yang dikenal query builder — tanpa whereRaw ia dibaca
            // sebagai nilai pembanding dan nomor selalu kembali ke 00001.
            $query = static::whereNotNull('nomor_kwitansi')
                ->whereRaw("nomor_kwitansi GLOB '[0-9]*'")
                ->lockForUpdate();
            $last = (int) $query->max(\DB::raw('CAST(nomor_kwitansi AS INTEGER)'));
        }

        $lastNum = max($last, (int) config('legacy.max_nomor_kwitansi', 0));

        return str_pad((string) ($lastNum + 1), 5, '0', STR_PAD_LEFT);
    }
}
