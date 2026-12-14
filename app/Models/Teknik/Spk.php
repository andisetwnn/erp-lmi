<?php

namespace App\Models\Teknik;

use App\Models\Master\Proyek;
use App\Models\Master\Subcon;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * SPK pembangunan. Diterbitkan lewat alur DDM (draft → diajukan → terbit / ditolak);
 * progres sesudah terbit mengikuti Opname Teknik Delta.
 */
class Spk extends Model
{
    protected $table = 'spk';

    public const LABEL_STATUS = [
        'draft' => 'Draft',
        'diajukan' => 'Menunggu persetujuan',
        'ditolak' => 'Ditolak',
        'terbit' => 'Terbit',
        'selesai' => 'Selesai',
        'ditutup' => 'Ditutup',
    ];

    public const WARNA_STATUS = [
        'draft' => 'zinc',
        'diajukan' => 'amber',
        'ditolak' => 'rose',
        'terbit' => 'emerald',
        'selesai' => 'sky',
        'ditutup' => 'zinc',
    ];

    /** Dicatat dari REKAP Excel progres Teknik; selain itu dibuat lewat alur permintaan → persetujuan. */
    public const SUMBER_EXCEL = 'excel';

    /** Status yang masih boleh diubah isinya oleh pembuat. */
    public const STATUS_TERBUKA = ['draft', 'ditolak'];

    /** Status yang "memegang" unit rumah — unit tidak boleh masuk SPK lain. */
    public const STATUS_MEMEGANG_UNIT = ['diajukan', 'terbit'];

    /** Ketentuan bawaan untuk cetakan SPK (Delta Group); bisa diubah per SPK. */
    public const KETENTUAN_BAWAAN = [
        'pph' => 4,
        'penalti' => 15,
        'denda_permil' => 1,
        'toleransi_hari' => 14,
        'toleransi_denda' => 3,
        'masa_pemeliharaan' => 90,
        'biaya_bersih' => 300000,
        'retensi' => 5,
        'termin' => [
            ['bayar' => 20, 'progres' => 25],
            ['bayar' => 25, 'progres' => 50],
            ['bayar' => 25, 'progres' => 75],
            ['bayar' => 25, 'progres' => 100],
        ],
    ];

    protected $fillable = [
        'proyek_id', 'nomor', 'jenis', 'sumber', 'judul', 'subcon_id',
        'tanggal_spk', 'tanggal_mulai', 'durasi_minggu', 'target_selesai',
        'nilai_kontrak', 'status', 'ketentuan', 'catatan', 'alasan_tolak',
        'created_by_user_id', 'diajukan_at', 'diajukan_by_user_id',
        'disetujui_at', 'disetujui_by_user_id', 'ditolak_at', 'ditolak_by_user_id',
    ];

    protected $casts = [
        'tanggal_spk' => 'date',
        'tanggal_mulai' => 'date',
        'target_selesai' => 'date',
        'durasi_minggu' => 'integer',
        'nilai_kontrak' => 'decimal:2',
        'ketentuan' => 'array',
        'diajukan_at' => 'datetime',
        'disetujui_at' => 'datetime',
        'ditolak_at' => 'datetime',
    ];

    public function proyek(): BelongsTo
    {
        return $this->belongsTo(Proyek::class);
    }

    public function subcon(): BelongsTo
    {
        return $this->belongsTo(Subcon::class);
    }

    public function lots(): HasMany
    {
        return $this->hasMany(SpkLot::class)->orderBy('urutan')->orderBy('id');
    }

    public function units(): HasMany
    {
        return $this->hasMany(SpkUnit::class);
    }

    public function jadwal(): HasMany
    {
        return $this->hasMany(SpkJadwal::class)->orderBy('minggu_ke');
    }

    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function penyetuju(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disetujui_by_user_id');
    }

    public function penolak(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ditolak_by_user_id');
    }

    public function bisaDiubah(): bool
    {
        return in_array($this->status, self::STATUS_TERBUKA, true);
    }

    public function labelStatus(): string
    {
        return self::LABEL_STATUS[$this->status] ?? $this->status;
    }

    public function warnaStatus(): string
    {
        return self::WARNA_STATUS[$this->status] ?? 'zinc';
    }

    /** Nomor bila sudah terbit, selain itu penanda permintaan. */
    public function label(): string
    {
        return $this->nomor ?: 'Permintaan #'.$this->id;
    }

    /** @return array<string, mixed> ketentuan SPK dilengkapi nilai bawaan */
    public function ketentuanLengkap(): array
    {
        return array_replace(self::KETENTUAN_BAWAAN, $this->ketentuan ?? []);
    }

    /**
     * Target kurva-S rencana: kumulatif minggu jadwal terakhir yang sudah lewat penuh
     * (meniru Spk::targetPada Delta). Null bila belum ada jadwal.
     */
    public function targetPada(?string $tanggal = null): ?float
    {
        $jadwal = $this->relationLoaded('jadwal') ? $this->jadwal : $this->jadwal()->get();

        if ($jadwal->isEmpty()) {
            return null;
        }

        $hari = $tanggal ?? now()->toDateString();
        $lewat = $jadwal->filter(fn (SpkJadwal $j) => $j->tanggal_selesai->toDateString() < $hari)->last();

        return (float) ($lewat?->rencana_kumulatif ?? 0);
    }
}
