<?php

namespace App\Models\Teknik;

use App\Support\TahapProgres;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Salinan item bobot pekerjaan untuk satu unit SPK — tidak ikut berubah bila master diubah. */
class SpkUnitTahapan extends Model
{
    protected $table = 'spk_unit_tahapan';

    protected $fillable = [
        'spk_unit_id', 'kode_grup', 'nama_grup', 'urutan_grup', 'nama', 'bobot',
        'minggu_ke', 'durasi_minggu', 'pecahan', 'urutan', 'persen',
    ];

    protected $casts = [
        'bobot' => 'decimal:4',
        'minggu_ke' => 'integer',
        'durasi_minggu' => 'integer',
        'pecahan' => 'array',
        'urutan' => 'integer',
        'urutan_grup' => 'integer',
        'persen' => 'decimal:2',
    ];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(SpkUnit::class, 'spk_unit_id');
    }

    /** @return list<array{persen: int, nama: string}> */
    public function tahap(): array
    {
        return TahapProgres::untuk((float) $this->bobot, (int) $this->durasi_minggu, $this->pecahan);
    }
}
