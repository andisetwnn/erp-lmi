<?php

namespace App\Models\Teknik;

use App\Support\TahapProgres;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Item pekerjaan berbobot. Pecahan = langkah bernama dengan persen kumulatif
 * (mis. Galian 25 → Lantai kerja 50 → Pembesian 75 → Cor 100); bila kosong,
 * jumlah tahap checklist ditentukan dari bobot × durasi (TahapProgres).
 */
class BobotPekerjaanItem extends Model
{
    protected $table = 'bobot_pekerjaan_item';

    protected $fillable = ['bobot_pekerjaan_grup_id', 'nama', 'bobot', 'minggu_ke', 'durasi_minggu', 'pecahan', 'urutan'];

    protected $casts = [
        'bobot' => 'decimal:4',
        'minggu_ke' => 'integer',
        'durasi_minggu' => 'integer',
        'pecahan' => 'array',
        'urutan' => 'integer',
    ];

    public function grup(): BelongsTo
    {
        return $this->belongsTo(BobotPekerjaanGrup::class, 'bobot_pekerjaan_grup_id');
    }

    /** @return list<array{persen: int, nama: string}> tahap checklist pengawas */
    public function tahap(): array
    {
        return TahapProgres::untuk((float) $this->bobot, (int) $this->durasi_minggu, $this->pecahan);
    }
}
