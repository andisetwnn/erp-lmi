<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * HP (atau peramban) yang sudah mengaktifkan notifikasi — satu langganan push
 * per perangkat, milik user yang mengaktifkannya.
 */
class NotifikasiPerangkat extends Model
{
    protected $table = 'notifikasi_perangkat';

    protected $fillable = [
        'user_id',
        'endpoint',
        'endpoint_hash',
        'kunci_p256dh',
        'kunci_auth',
        'perangkat',
        'terakhir_terkirim_at',
        'terakhir_gagal_at',
        'galat',
    ];

    protected $hidden = ['endpoint', 'kunci_p256dh', 'kunci_auth'];

    protected $casts = [
        'terakhir_terkirim_at' => 'datetime',
        'terakhir_gagal_at' => 'datetime',
    ];

    public static function hashDari(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
