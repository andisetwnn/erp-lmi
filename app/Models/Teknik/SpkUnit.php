<?php

namespace App\Models\Teknik;

use App\Models\Master\Rumah;
use App\Models\Master\TipeRumah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Unit rumah dalam SPK beserta harga borongan dan salinan bobot pekerjaannya. */
class SpkUnit extends Model
{
    protected $table = 'spk_unit';

    protected $fillable = ['spk_id', 'spk_lot_id', 'rumah_id', 'tipe_rumah_id', 'tipe_nama', 'harga_borongan', 'tambahan'];

    protected $casts = [
        'harga_borongan' => 'decimal:2',
        'tambahan' => 'array',
    ];

    public function spk(): BelongsTo
    {
        return $this->belongsTo(Spk::class);
    }

    public function lot(): BelongsTo
    {
        return $this->belongsTo(SpkLot::class, 'spk_lot_id');
    }

    public function rumah(): BelongsTo
    {
        return $this->belongsTo(Rumah::class);
    }

    public function tipeRumah(): BelongsTo
    {
        return $this->belongsTo(TipeRumah::class);
    }

    public function tahapan(): HasMany
    {
        return $this->hasMany(SpkUnitTahapan::class)->orderBy('urutan');
    }

    /** Harga borongan + seluruh tambahan (upah / pekerjaan tambahan). */
    public function totalBorongan(): float
    {
        return (float) $this->harga_borongan
            + collect($this->tambahan ?? [])->sum(fn ($t) => (float) ($t['nominal'] ?? 0));
    }

    /** Progres unit = Σ(bobot × persen) / Σ bobot (meniru SpkUnit::progress Delta). */
    public function progres(): float
    {
        $tahapan = $this->relationLoaded('tahapan') ? $this->tahapan : $this->tahapan()->get();
        $total = (float) $tahapan->sum('bobot');

        return $total > 0
            ? round($tahapan->sum(fn (SpkUnitTahapan $t) => (float) $t->bobot * (float) $t->persen / 100) / $total * 100, 2)
            : 0.0;
    }
}
