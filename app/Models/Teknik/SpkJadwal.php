<?php

namespace App\Models\Teknik;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu minggu kurva-S rencana SPK (kumulatif %). */
class SpkJadwal extends Model
{
    protected $table = 'spk_jadwal';

    protected $fillable = ['spk_id', 'minggu_ke', 'tanggal_mulai', 'tanggal_selesai', 'rencana_kumulatif'];

    protected $casts = [
        'minggu_ke' => 'integer',
        'tanggal_mulai' => 'date',
        'tanggal_selesai' => 'date',
        'rencana_kumulatif' => 'decimal:4',
    ];

    public function spk(): BelongsTo
    {
        return $this->belongsTo(Spk::class);
    }
}
