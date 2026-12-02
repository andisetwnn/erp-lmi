<?php

namespace App\Models\Master;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Data legal satu unit rumah: PBG, sertifikat, NOP PBB, PPJB, AJB, balik nama.
 *
 * Barisnya terbentuk saat isian pertama. Statusnya dihitung dari isian, bukan
 * disimpan — lihat catatan di migration-nya.
 */
class Sertifikat extends Model
{
    protected $table = 'sertifikat';

    protected $fillable = [
        'rumah_id',
        'pbg_nomor',
        'pbg_tanggal',
        'sertifikat_pengajuan_id',
        'luas_diajukan',
        'luas_sertifikat',
        'luas_sertifikat_2',
        'nomor_sertifikat',
        'nib',
        'nib_2',
        'hgb_induk',
        'tanggal_terbit',
        'nop_pbb',
        'ppjb_nomor',
        'ppat',
        'ajb_nomor',
        'ajb_tanggal',
        'balik_nama_tanggal',
        'balik_nama_kode',
        'file_path',
        'file_original_name',
        'sertifikat_serah_terima_id',
        'catatan',
        'updated_by_user_id',
    ];

    protected $casts = [
        'luas_diajukan' => 'decimal:2',
        'luas_sertifikat' => 'decimal:2',
        'luas_sertifikat_2' => 'decimal:2',
        'tanggal_terbit' => 'date',
        'pbg_tanggal' => 'date',
        'ajb_tanggal' => 'date',
        'balik_nama_tanggal' => 'date',
    ];

    /** Urutan tahap, dipakai saringan dan lencana status. */
    public const STATUS = [
        'diajukan' => 'Diajukan',
        'terbit' => 'Terbit',
        'di_bank' => 'Di Bank',
    ];

    public function rumah(): BelongsTo
    {
        return $this->belongsTo(Rumah::class);
    }

    public function pengajuan(): BelongsTo
    {
        return $this->belongsTo(SertifikatPengajuan::class, 'sertifikat_pengajuan_id');
    }

    public function serahTerima(): BelongsTo
    {
        return $this->belongsTo(SertifikatSerahTerima::class, 'sertifikat_serah_terima_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * Sertifikatnya sudah terbit — nomornya yang menentukan, bukan tanggalnya.
     * Sertifikat elektronik dikenali lewat NIB-nya saja.
     */
    public function sudahTerbit(): bool
    {
        return filled($this->nomor_sertifikat) || filled($this->nib);
    }

    /** Nomor yang ditampilkan: nomor sertifikat kalau ada, kalau tidak NIB-nya. */
    public function nomorTampil(): ?string
    {
        return $this->nomor_sertifikat ?: $this->nib;
    }

    /**
     * Luas sertifikat tidak cocok dengan luas tanah tipe rumahnya.
     *
     * Bidang kedua di Excel legal punya dua arti: sisa tanah unit yang sama
     * (dijumlahkan, mis. 10 + 50) atau bidang lama sebelum digabung jadi
     * sertifikat baru (tidak dijumlahkan). Dianggap cocok kalau salah satunya pas.
     */
    public function luasBeda(float $luasTipe): bool
    {
        if ($this->luas_sertifikat === null || $luasTipe <= 0) {
            return false;
        }

        $pas = fn (float $luas) => abs($luas - $luasTipe) < 0.001;

        return ! $pas((float) $this->luas_sertifikat)
            && ($this->luas_sertifikat_2 === null || ! $pas((float) $this->luas_sertifikat + (float) $this->luas_sertifikat_2));
    }

    public function sudahDiBank(): bool
    {
        return $this->sertifikat_serah_terima_id !== null;
    }

    /** Status dibaca dari belakang: yang paling jauh menentukan posisinya. */
    public function status(): string
    {
        return match (true) {
            $this->sudahDiBank() => 'di_bank',
            $this->sudahTerbit() => 'terbit',
            default => 'diajukan',
        };
    }

    public function labelStatus(): string
    {
        return self::STATUS[$this->status()] ?? $this->status();
    }

    /**
     * Luas yang berlaku: yang terbit kalau ada, kalau belum ya yang diajukan.
     * Hasil ukur BPN kerap berbeda dari yang diajukan.
     */
    public function luasBerlaku(): ?float
    {
        return $this->luas_sertifikat !== null
            ? (float) $this->luas_sertifikat
            : ($this->luas_diajukan !== null ? (float) $this->luas_diajukan : null);
    }
}
