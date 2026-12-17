<?php

namespace App\Models\Master;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProspectCustomer extends Model
{
    protected $table = 'prospect_customer';

    /**
     * Jumlah kontak darurat minimal sebelum link TTD konsumen dibuat.
     *
     * Dulu syarat FINISH, sehingga ikut menahan booking. Sejak 8 Des 2026 boleh
     * menyusul, seperti tempat kerja: yang dibutuhkan bank saat berkas KPR, bukan
     * saat unit dipesan.
     */
    public const MIN_KONTAK_DARURAT = 2;

    /**
     * Status SPR yang masih berjalan menuju akad. Selama konsumen punya SPR
     * berstatus ini, ia tidak bisa dipesankan unit lain; sesudah akad atau batal, bisa lagi.
     */
    public const STATUS_SPR_BERJALAN = ['draft', 'submitted', 'approved'];

    /** Nilai pilihan "(Data Menyusul)" di dropdown perusahaan; bukan baris di master tempat kerja. */
    public const TEMPAT_KERJA_MENYUSUL = 'menyusul';

    /** Sumber info pilihan (untuk dropdown). */
    public const SUMBER_OPTIONS = [
        'Instagram',
        'TikTok',
        'Facebook',
        'WhatsApp Broadcast',
        'Referral',
        'Pameran',
        'Brosur',
        'Iklan Online',
        'Walk-in',
        'Kantor',
        'Telemarketing',
        'Lainnya',
    ];

    protected $fillable = [
        'sales_id',
        'proyek_id',
        'nama_lengkap',
        'hp',
        'hp_2',
        'sumber',
        'nik',
        'tempat_lahir',
        'tanggal_lahir',
        'jenis_kelamin',
        'agama',
        'status_perkawinan',
        'pekerjaan_ktp',
        'penghasilan_bulanan',
        'npwp',
        'foto_ktp',
        'tempat_kerja_id',
        'tempat_kerja_menyusul',
        'bank_id',
        'nomor_rekening',
        'rekening_atas_nama',
        'bi_kol',
        'bi_dbr',
        'bi_keterangan',
        'alamat',
        'rt_rw',
        'provinsi_code',
        'provinsi_nama',
        'kota_code',
        'kota_nama',
        'kecamatan_code',
        'kecamatan_nama',
        'kelurahan_code',
        'kelurahan_nama',
        'status',
        'catatan',
    ];

    protected $attributes = [
        'status' => 'cold',
    ];

    protected $casts = [
        'bi_dbr' => 'decimal:2',
        'penghasilan_bulanan' => 'decimal:2',
        'tanggal_lahir' => 'date',
        'tempat_kerja_menyusul' => 'boolean',
    ];

    /**
     * Nama konsumen selalu huruf besar (16 Des 2026) supaya seragam di semua laporan.
     * Dipasang di model, bukan di layar: data masuk dari DBOS, Master Customer, dan
     * impor — cukup satu jalur lupa untuk membuat daftar nama campur lagi.
     */
    protected function namaLengkap(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value) => self::normalNama($value),
        );
    }

    /** Spasi dirapikan, lalu huruf besar semua — "Budi  santoso, S.Pd" → "BUDI SANTOSO, S.PD". */
    public static function normalNama(?string $nama): ?string
    {
        if ($nama === null) {
            return null;
        }

        return mb_strtoupper(trim((string) preg_replace('/\s+/u', ' ', $nama)), 'UTF-8');
    }

    public function sales(): BelongsTo
    {
        return $this->belongsTo(Sales::class);
    }

    public function proyek(): BelongsTo
    {
        return $this->belongsTo(Proyek::class);
    }

    public function statusLog(): HasMany
    {
        return $this->hasMany(ProspectCustomerStatusLog::class)->orderByDesc('created_at');
    }

    public function booking(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function tempatKerja(): BelongsTo
    {
        return $this->belongsTo(TempatKerja::class);
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    public function kontakDarurat(): HasMany
    {
        return $this->hasMany(ProspectCustomerKontakDarurat::class);
    }

    public function spr(): HasMany
    {
        return $this->hasMany(Spr::class);
    }

    /**
     * Konsumen yang boleh dipesankan unit: tidak sedang punya booking berlaku
     * atau SPR yang belum akad.
     *
     * Dicek per NIK, bukan hanya per baris prospect. Orang yang sama bisa
     * tercatat dua kali (dua sales, atau sales yang sama membuat ulang), dan
     * tanpa ini salinan keduanya lolos dipesankan unit lain selagi SPR
     * pertamanya masih berjalan.
     */
    public function scopeBebasDipesan(Builder $query): Builder
    {
        $terikat = fn ($q) => $q
            ->whereExists(Spr::query()->whereColumn('spr.prospect_customer_id', 'pt.id')
                ->whereIn('spr.status', self::STATUS_SPR_BERJALAN)->toBase())
            ->orWhereExists(Booking::query()->masihBerlaku()->whereColumn('booking.prospect_customer_id', 'pt.id')->toBase());

        $nikTerikat = static::query()->from('prospect_customer as pt')
            ->whereNotNull('pt.nik')
            ->where($terikat)
            ->select('pt.nik');

        return $query
            ->whereDoesntHave('booking', fn ($b) => $b->masihBerlaku())
            ->whereDoesntHave('spr', fn ($s) => $s->whereIn('spr.status', self::STATUS_SPR_BERJALAN))
            ->where(fn ($w) => $w->whereNull('prospect_customer.nik')
                ->orWhereNotIn('prospect_customer.nik', $nikTerikat));
    }

    /** SPR ber-e-Materai yang masih berlaku: data konsumen yang tercetak di dalamnya tidak boleh berubah lagi. */
    public function sprBermaterai(): ?Spr
    {
        return $this->spr()
            ->whereNotNull('materai_stamped_at')
            ->whereNotIn('status', ['rejected', 'cancelled'])
            ->latest('materai_stamped_at')
            ->first();
    }

    /**
     * SPR yang sudah ditandatangani konsumen tapi belum ber-e-Materai.
     *
     * @return Collection<int, Spr>
     */
    public function sprMenungguMaterai(): Collection
    {
        return $this->spr()
            ->whereNotNull('konsumen_signed_at')
            ->whereNull('materai_stamped_at')
            ->whereIn('status', ['submitted', 'approved'])
            ->get();
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            'cold' => 'blue',
            'warm' => 'amber',
            'hot' => 'red',
            'finish' => 'green',
            'archive' => 'stone',
            default => 'zinc',
        };
    }

    public function alamatLengkap(): string
    {
        $parts = array_filter([
            $this->alamat,
            $this->kelurahan_nama,
            $this->kecamatan_nama,
            $this->kota_nama,
            $this->provinsi_nama,
        ]);

        return implode(', ', $parts);
    }

    public function biCheckingComplete(): bool
    {
        return $this->bi_kol !== null && $this->bi_dbr !== null;
    }

    /**
     * Cek apakah prospect sudah lengkap untuk naik ke status FINISH.
     */
    public function readyForFinish(): bool
    {
        return empty($this->missingForFinish());
    }

    /**
     * Checklist lengkap untuk status FINISH.
     * Return: [ ['label' => '...', 'ok' => bool], ... ]
     * Single source of truth — dipakai di modal, toast, dan validation.
     */
    public function finishChecklist(): array
    {
        return [
            ['label' => 'NIK 16 digit',            'ok' => self::nikBaku($this->nik)],
            ['label' => 'NPWP',                    'ok' => ! empty($this->npwp)],
            ['label' => 'Foto KTP',                'ok' => ! empty($this->foto_ktp)],
            ['label' => 'Alamat KTP',              'ok' => ! empty($this->alamat)],
            ['label' => 'BI Checking KOL',         'ok' => $this->bi_kol !== null],
            ['label' => 'BI Checking DBR',         'ok' => $this->bi_dbr !== null],
            ['label' => 'Perusahaan',              'ok' => ! empty($this->tempat_kerja_id) || $this->tempat_kerja_menyusul],
        ];
    }

    /** NIK KTP: tepat 16 digit angka. */
    public static function nikBaku(?string $nik): bool
    {
        return $nik !== null && preg_match('/^\d{16}$/', $nik) === 1;
    }

    /**
     * Data yang wajib lengkap sebelum link TTD konsumen dibuat.
     *
     * Nama dan alamat kantor satu paket karena keduanya tercetak di SPR.
     * Kontak darurat tidak tercetak, tetapi dibutuhkan bank untuk berkas KPR;
     * TTD adalah titik terakhir sales masih memegang konsumennya.
     *
     * @return list<string>
     */
    public function missingForTtd(): array
    {
        $kurang = match (true) {
            ! $this->tempatKerja => ['Perusahaan', 'Alamat Kantor'],
            blank($this->tempatKerja->alamat) => ['Alamat Kantor'],
            default => [],
        };

        if ($this->jumlahKontakDarurat() < self::MIN_KONTAK_DARURAT) {
            $kurang[] = 'Kontak Darurat (min '.self::MIN_KONTAK_DARURAT.')';
        }

        return $kurang;
    }

    public function jumlahKontakDarurat(): int
    {
        return $this->relationLoaded('kontakDarurat')
            ? $this->kontakDarurat->count()
            : $this->kontakDarurat()->count();
    }

    /** Prospect yang perusahaan atau alamat kantornya belum lengkap. */
    public function scopeTempatKerjaBelumLengkap(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('tempat_kerja_id')
            ->orWhereHas('tempatKerja', fn ($tk) => $tk->tanpaAlamat()));
    }

    /** Prospect yang belum bisa dikirimi link TTD: data kantor atau kontak darurat belum lengkap. */
    public function scopeDataTtdBelumLengkap(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->tempatKerjaBelumLengkap()
            ->orHas('kontakDarurat', '<', self::MIN_KONTAK_DARURAT));
    }

    /**
     * Field yang masih perlu dilengkapi untuk FINISH.
     */
    public function missingForFinish(): array
    {
        return collect($this->finishChecklist())
            ->reject(fn ($c) => $c['ok'])
            ->pluck('label')
            ->all();
    }
}
