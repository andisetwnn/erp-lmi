<?php

namespace App\Models;

use App\Support\Notifikasi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Permission\Models\Role;

/**
 * Satu baris = peran ini menerima kejadian ini, di lonceng dan di HP.
 * Diatur di User Akses › Notifikasi.
 */
class NotifikasiAturan extends Model
{
    protected $table = 'notifikasi_aturan';

    protected $fillable = ['role_id', 'event'];

    protected static function booted(): void
    {
        static::saved(fn () => Notifikasi::lupakan());
        static::deleted(fn () => Notifikasi::lupakan());
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }
}
