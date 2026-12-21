<?php

namespace App\Models\Master;

use App\Models\User;
use App\Support\BusinessActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

// Observer registered di AppServiceProvider::boot() (pattern existing project)
class Rumah extends Model
{
    /** Biaya tambahan dicicil 4 kali di SPR Lembar Kedua (keputusan Admin Sales, 14 Des 2026). */
    public const ANGSURAN_BIAYA_TAMBAHAN = 4;

    protected $table = 'rumah';

    protected $fillable = [
        'proyek_id',
        'tipe_rumah_id',
        'blok',
        'nomor_unit',
        'biaya_tambahan',
        'discount',
        'ppn',
        'status',
        'progres_fisik',
        'lot',
        'subcon_id',
        'progres_updated_at',
        'progres_updated_by_user_id',
        'tanggal_launching',
        'siteplan_x',
        'siteplan_y',
        'siteplan_w',
        'siteplan_h',
        'siteplan_points',
        'updated_by_user_id',
    ];

    protected $casts = [
        'biaya_tambahan' => 'decimal:2',
        'discount' => 'decimal:2',
        'ppn' => 'decimal:2',
        // Dua angka di belakang koma, persis seperti Excel progres Admin Teknik.
        'progres_fisik' => 'float',
        'lot' => 'integer',
        'progres_updated_at' => 'datetime',
        'tanggal_launching' => 'date',
        'siteplan_x' => 'decimal:2',
        'siteplan_y' => 'decimal:2',
        'siteplan_w' => 'decimal:2',
        'siteplan_h' => 'decimal:2',
        'siteplan_points' => 'array',
    ];

    /**
     * Ubah status unit dan catat setiap perpindahannya ke Monitoring.
     *
     * Lewat query, bukan update() pada model: model yang dimuat sebelum perubahan
     * lain dalam transaksi yang sama bisa membawa status lama di memori, sehingga
     * update() menganggap tidak ada yang berubah.
     *
     * @param  int|list<int>  $ids
     * @param  list<string>|null  $hanyaDari  hanya unit yang sedang berstatus ini yang diubah
     */
    public static function ubahStatus(int|array $ids, string $status, string $sebab, ?array $hanyaDari = null, bool $manual = false): int
    {
        $daftar = static::query()
            ->whereIn('id', (array) $ids)
            ->where('status', '!=', $status)
            ->when($hanyaDari !== null, fn ($q) => $q->whereIn('status', $hanyaDari))
            ->get();

        $berubah = 0;
        foreach ($daftar as $rumah) {
            $dari = $rumah->status;

            if (static::whereKey($rumah->id)->where('status', $dari)->update(['status' => $status])) {
                $berubah++;
                BusinessActivityLogger::unitStatusChanged($rumah, $dari, $status, $sebab, $manual);
            }
        }

        return $berubah;
    }

    public function proyek(): BelongsTo
    {
        return $this->belongsTo(Proyek::class);
    }

    public function tipeRumah(): BelongsTo
    {
        return $this->belongsTo(TipeRumah::class);
    }

    /** Subkontraktor yang membangun unit ini. */
    public function subcon(): BelongsTo
    {
        return $this->belongsTo(Subcon::class);
    }

    public function virtualAccount(): HasMany
    {
        return $this->hasMany(VirtualAccount::class);
    }

    public function booking(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function biayaTambahanRealisasi(): HasMany
    {
        return $this->hasMany(BiayaTambahanRealisasi::class);
    }

    /**
     * Sertifikat unit ini. Satu unit satu sertifikat — kuncinya unik di
     * tabelnya, jadi relasinya tunggal meski lahir dari pengajuan kolektif.
     */
    public function sertifikat(): HasOne
    {
        return $this->hasOne(Sertifikat::class);
    }

    public function spr(): HasMany
    {
        return $this->hasMany(Spr::class);
    }

    /**
     * SPR yang masih memegang unit ini. Dipakai arsip sertifikat untuk
     * menemukan notaris dan tanggal AJB-nya lewat rencana akad.
     */
    public function sprAktif(): HasOne
    {
        // Saringan status harus di dalam ofMany: latestOfMany biasa memilih SPR bernomor
        // terbesar dulu, baru menyaring status — unit akad yang belakangan kemasukan SPR
        // batal hasil impor (DB-05, 21 Des 2026) jadi tampak tanpa SPR aktif.
        // Kolomnya disebut lengkap: tabel spr digabung dengan dirinya sendiri.
        return $this->hasOne(Spr::class)->ofMany(['id' => 'max'], function (Builder $q) {
            $q->whereIn('spr.status', ['approved', 'akad']);
        });
    }

    public function progresLog(): HasMany
    {
        return $this->hasMany(RumahProgresLog::class)->orderByDesc('created_at');
    }

    public function progresUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'progres_updated_by_user_id');
    }

    public function bookingAktif(): ?Booking
    {
        return $this->booking()->where('status', 'aktif')->latest()->first();
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * Bentuk baku nomor unit yang disimpan: tanpa nol di depan.
     *
     * "08" dan "8" adalah unit fisik yang sama, tapi kolomnya teks — tanpa
     * penyeragaman ini keduanya lolos sebagai dua baris berbeda dari
     * unique(proyek_id, blok, nomor_unit), dan satu kavling punya dua record.
     *
     * Nilai non-angka ("4A") dibiarkan apa adanya.
     */
    public static function normalNomorUnit(mixed $nomor): string
    {
        $n = trim((string) $nomor);

        return ctype_digit($n) ? (ltrim($n, '0') ?: '0') : $n;
    }

    /**
     * Kata kunci pencarian unit, disesuaikan ke bentuk simpanannya.
     *
     * Yang terbaca pengguna di layar "AF-08", yang tersimpan "AF-8". Tanpa
     * penyesuaian ini, mengetik persis seperti yang tertera justru tidak
     * menemukan apa pun — kesalahan yang menyalahkan pengguna atas bentuk
     * penyimpanan yang tidak pernah ia lihat.
     *
     * Yang dibuang hanya nol di awal kata, sesudah tanda hubung, atau sesudah
     * jokaritas "%" — sebagian pemanggil sudah membungkus kata kuncinya sebelum
     * sampai ke sini, dan "%08%" harus tetap tertangani.
     *
     * Nomor lain yang memuat nol — nomor SPR "00190", NIK — tidak ikut terpotong
     * selama fungsi ini dipakai pada kondisi nomor unit saja. Kata kunci yang
     * sama biasanya juga menyaring kolom-kolom itu, jadi jangan dipasang di
     * seluruh kondisi pencarian sekaligus.
     */
    public static function normalCari(string $kata): string
    {
        $kata = trim($kata);

        return preg_replace('/(^|-|%)0+(?=\d)/', '$1', $kata) ?? $kata;
    }

    /**
     * Kata kunci yang berbentuk kode unit, diurai jadi blok dan nomor baku.
     *
     * Orang menulis unit yang sama dengan banyak cara — "CD-20", "CD20",
     * "cd 20", "CD-020". Blok dan nomor tersimpan di dua kolom, jadi
     * pencocokan per kolom tidak pernah menemukan "CD-20", dan pencocokan
     * gabungan "blok-nomor" tidak menemukan "CD20".
     *
     * @return array{0: string, 1: string}|null [blok, nomor], atau null bila kata kunci bukan kode unit
     */
    public static function uraiKodeUnit(string $kata): ?array
    {
        if (! preg_match('/^\s*([A-Za-z]+)\s*-?\s*(\d+)\s*$/', $kata, $m)) {
            return null;
        }

        return [strtoupper($m[1]), self::normalNomorUnit($m[2])];
    }

    /**
     * Unit yang persis dimaksud kata kunci berbentuk kode unit.
     *
     * Bila kata kunci bukan kode unit, kondisi ini tidak cocok dengan apa pun,
     * sehingga aman dipasang di dalam `orWhere` / `orWhereHas('rumah', ...)`
     * pencarian mana saja tanpa mengubah hasil pencarian lainnya.
     */
    public function scopeCariKodeUnit(Builder $query, string $kata): Builder
    {
        $unit = self::uraiKodeUnit($kata);

        if ($unit === null) {
            return $query->whereRaw('1 = 0');
        }

        // LIKE tanpa jokaritas, bukan '=': di SQLite '=' peka huruf besar-kecil.
        return $query->where($query->qualifyColumn('blok'), 'like', $unit[0])
            ->where($query->qualifyColumn('nomor_unit'), $unit[1]);
    }

    /**
     * Penyeragaman dipasang di model, bukan di layar atau importer.
     *
     * Unit lahir dari tiga jalur — Master Rumah, importer SOP, dan importer
     * stok kavling — dan dua di antaranya dulu menyimpan versi berpadding
     * sementara yang satu lagi tidak. Selama aturannya dititipkan ke pemanggil,
     * cukup satu jalur lupa untuk melahirkan unit kembar.
     */
    protected function nomorUnit(): Attribute
    {
        return Attribute::make(
            set: fn ($value) => self::normalNomorUnit($value),
        );
    }

    /**
     * Kode unit display, mis. "DC-08". Yang disimpan tanpa nol di depan,
     * yang ditampilkan selalu dua digit — supaya UI dan laporan operasional
     * seragam (DC-8 vs DC-08).
     */
    protected function kodeUnit(): Attribute
    {
        return Attribute::make(
            get: fn () => "{$this->blok}-".str_pad((string) $this->nomor_unit, 2, '0', STR_PAD_LEFT),
        );
    }

    /** Progres bangunan untuk dibaca orang, mis. "87,27" atau "100" — tanpa tanda %. */
    protected function progresTeks(): Attribute
    {
        return Attribute::make(
            get: fn () => self::teksPersen($this->progres_fisik),
        );
    }

    /**
     * Persen bergaya Indonesia: koma desimal, nol di belakang koma dibuang.
     * 87.27 → "87,27", 80.5 → "80,5", 100.0 → "100".
     */
    public static function teksPersen(float|int|string|null $nilai): string
    {
        return rtrim(rtrim(number_format((float) $nilai, 2, ',', '.'), '0'), ',');
    }

    /** Nomor unit dgn zero-pad 2 digit ("8" → "08"). Untuk display standalone. */
    protected function nomorUnitPadded(): Attribute
    {
        return Attribute::make(
            get: fn () => str_pad((string) $this->nomor_unit, 2, '0', STR_PAD_LEFT),
        );
    }

    /** Luas tanah = ambil dari tipe (semua unit tipe sama luasnya). */
    protected function luasTanah(): Attribute
    {
        return Attribute::make(
            get: fn () => (float) ($this->tipeRumah?->luas_tanah ?? 0),
        );
    }

    /** Luas bangunan ikut tipe (gak berubah per-unit). */
    protected function luasBangunan(): Attribute
    {
        return Attribute::make(
            get: fn () => (float) ($this->tipeRumah?->luas_bangunan ?? 0),
        );
    }

    /**
     * Harga jual efektif untuk unit ini = harga master tipe.
     * Field `biaya_tambahan` (hook/view/dll) diproses TERPISAH via tabel
     * `biaya_tambahan_realisasi`, tidak masuk ke SPR / total harga.
     */
    protected function hargaJual(): Attribute
    {
        return Attribute::make(
            get: fn () => (float) ($this->tipeRumah?->harga_jual ?? 0),
        );
    }

    /**
     * Total nominal realisasi biaya tambahan yg sudah dibayar (tidak refunded).
     * Butuh eager-load biayaTambahanRealisasi supaya tidak N+1.
     */
    protected function totalRealisasiBiayaTambahan(): Attribute
    {
        return Attribute::make(
            get: fn () => (float) $this->biayaTambahanRealisasi
                ->where('is_refunded', false)
                ->sum('jumlah'),
        );
    }

    /** Sisa biaya tambahan yg belum dibayar = biaya_tambahan − total realisasi. */
    protected function sisaBiayaTambahan(): Attribute
    {
        return Attribute::make(
            get: fn () => max(0, (float) $this->biaya_tambahan - $this->total_realisasi_biaya_tambahan),
        );
    }

    /**
     * Nominal tiap angsuran biaya tambahan: dibagi rata dalam rupiah bulat,
     * sisa pembagian ditaruh di angsuran terakhir supaya jumlahnya tepat.
     *
     * @return list<float>
     */
    public function angsuranBiayaTambahan(int $kali = self::ANGSURAN_BIAYA_TAMBAHAN): array
    {
        $total = (int) round((float) $this->biaya_tambahan);
        if ($total <= 0 || $kali < 1) {
            return [];
        }

        $rata = intdiv($total, $kali);
        $angsuran = array_fill(0, $kali, (float) $rata);
        $angsuran[$kali - 1] += $total - $rata * $kali;

        return $angsuran;
    }
}
