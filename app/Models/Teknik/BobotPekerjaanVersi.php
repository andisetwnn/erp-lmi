<?php

namespace App\Models\Teknik;

use App\Models\Master\TipeRumah;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Salinan bobot pekerjaan satu tipe pada satu waktu — riwayat perubahan bobot. */
class BobotPekerjaanVersi extends Model
{
    protected $table = 'bobot_pekerjaan_versi';

    protected $fillable = ['tipe_rumah_id', 'user_id', 'label', 'total', 'isi'];

    protected $casts = ['total' => 'decimal:2', 'isi' => 'array'];

    public function tipeRumah(): BelongsTo
    {
        return $this->belongsTo(TipeRumah::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
