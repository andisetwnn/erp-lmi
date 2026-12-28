<?php

namespace App\Models\Master;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Perusahaan extends Model
{
    protected $table = 'perusahaan';

    protected $fillable = [
        'nama',
        'kode_surat',
        'logo',
        'alamat',
        'no_telepon',
        'uraian_biaya_tambahan',
        'pihak_kedua_nama',
        'pihak_kedua_alamat',
        'pihak_kedua_telepon',
        'pihak_kedua_bank',
        'pihak_kedua_no_rekening',
        'batas_persetujuan_direktur',
        'batas_po_gantung_hari',
        'notif_hp_aktif',
        'notif_jam_tenang_mulai',
        'notif_jam_tenang_selesai',
        'updated_by_user_id',
    ];

    protected $casts = [
        'batas_persetujuan_direktur' => 'decimal:2',
        'batas_po_gantung_hari' => 'integer',
        'notif_hp_aktif' => 'boolean',
    ];

    public function coa(): HasMany
    {
        return $this->hasMany(Coa::class);
    }
}
