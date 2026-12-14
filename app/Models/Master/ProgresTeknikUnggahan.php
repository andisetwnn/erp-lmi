<?php

namespace App\Models\Master;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu kali unggah Excel progres dari Admin Teknik — sumber progres bangunan
 * dan LOT di Data Rumah sejak 10 Des 2026.
 */
class ProgresTeknikUnggahan extends Model
{
    protected $table = 'progres_teknik_unggahan';

    protected $fillable = [
        'proyek_id',
        'tanggal_progres',
        'nama_berkas',
        'path_berkas',
        'jumlah_unit',
        'jumlah_diperbarui',
        'ringkasan',
        'rekap_spk',
        'dilewati',
        'uploaded_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'tanggal_progres' => 'date',
            'jumlah_unit' => 'integer',
            'jumlah_diperbarui' => 'integer',
            'ringkasan' => 'array',
            'rekap_spk' => 'array',
            'dilewati' => 'array',
        ];
    }

    public function proyek(): BelongsTo
    {
        return $this->belongsTo(Proyek::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    /**
     * Unggahan minggu sebelumnya di proyek yang sama — sumber angka "minggu lalu".
     * Dibandingkan menurut tanggal progres, bukan urutan unggah, supaya unggahan ulang
     * untuk minggu yang sama (berkas yang dibetulkan) tetap dibandingkan dengan minggu lalu.
     */
    public function sebelumnya(): ?self
    {
        return static::where('proyek_id', $this->proyek_id)
            ->whereDate('tanggal_progres', '<', $this->tanggal_progres)
            ->latest('tanggal_progres')->latest('id')
            ->first();
    }

    /** Unggahan paling akhir untuk satu proyek — itu keadaan progres yang sedang berlaku. */
    public static function terakhir(?int $proyekId): ?self
    {
        return $proyekId ? static::where('proyek_id', $proyekId)->latest('id')->first() : null;
    }
}
