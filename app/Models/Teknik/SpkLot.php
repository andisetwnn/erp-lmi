<?php

namespace App\Models\Teknik;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Kelompok unit dalam satu SPK (LOT). */
class SpkLot extends Model
{
    protected $table = 'spk_lot';

    protected $fillable = ['spk_id', 'nama', 'urutan'];

    protected $casts = ['urutan' => 'integer'];

    public function spk(): BelongsTo
    {
        return $this->belongsTo(Spk::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(SpkUnit::class);
    }
}
