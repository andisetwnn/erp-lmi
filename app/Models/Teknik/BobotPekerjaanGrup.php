<?php

namespace App\Models\Teknik;

use App\Models\Master\TipeRumah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Grup pekerjaan (I, II, III…) dalam bobot pekerjaan satu tipe rumah. */
class BobotPekerjaanGrup extends Model
{
    protected $table = 'bobot_pekerjaan_grup';

    protected $fillable = ['tipe_rumah_id', 'kode', 'nama', 'urutan'];

    protected $casts = ['urutan' => 'integer'];

    public function tipeRumah(): BelongsTo
    {
        return $this->belongsTo(TipeRumah::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BobotPekerjaanItem::class)->orderBy('urutan')->orderBy('id');
    }
}
