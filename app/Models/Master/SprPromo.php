<?php

namespace App\Models\Master;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu promo yang menempel di satu SPR beserta potongannya. Satu SPR boleh
 * lebih dari satu promo; ringkasannya (jumlah potongan) tetap di kolom promo_* SPR.
 */
class SprPromo extends Model
{
    protected $table = 'spr_promo';

    protected $fillable = [
        'spr_id',
        'promo_penjualan_id',
        'potongan_utj',
        'potongan_um',
        'syarat_terpenuhi',
        'alasan',
        'oleh_user_id',
    ];

    protected $casts = [
        'potongan_utj' => 'decimal:2',
        'potongan_um' => 'decimal:2',
        'syarat_terpenuhi' => 'boolean',
    ];

    public function spr(): BelongsTo
    {
        return $this->belongsTo(Spr::class);
    }

    public function promoPenjualan(): BelongsTo
    {
        return $this->belongsTo(PromoPenjualan::class);
    }

    public function oleh(): BelongsTo
    {
        return $this->belongsTo(User::class, 'oleh_user_id');
    }

    public function totalPotongan(): float
    {
        return (float) $this->potongan_utj + (float) $this->potongan_um;
    }
}
