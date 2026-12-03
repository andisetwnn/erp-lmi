<?php

use App\Exports\DataLegalExport;
use App\Livewire\Concerns\Sortable;
use App\Models\Master\ProspectCustomer;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Sertifikat;
use App\Models\Master\Spr;
use App\Support\BusinessActivityLogger;
use App\Support\ProyekAktif;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Perizinan — Data Sertifikat: satu tabel dokumen legal untuk semua unit proyek.
 *
 * Enam tahap dokumen per unit mengikuti Excel tim legal (2 Des 2026):
 * PBG → Sertifikat → NOP PBB → Akad & PPJB → AJB → Balik Nama. Tanggal akad
 * dan bank dibaca dari SPR; selebihnya diisi di sel — Enter menyimpan lalu
 * pindah ke unit berikutnya — supaya setumpuk dokumen bisa dicatat berurutan.
 * Pengajuan ke BPN dan penyerahan ke bank (alur lama) tidak dipakai.
 */
new #[Title('Data Sertifikat')] class extends Component
{
    use Sortable, WithFileUploads, WithPagination;

    #[Url(as: 'proyek')]
    public ?int $proyekId = null;

    public string $cari = '';

    public string $filterNotaris = '';

    /** Kode RINGKASAN yang sedang menyaring tabel; kosong = semua unit. */
    public string $tahap = '';

    public string $perPage = '50';

    /** @var list<string> */
    public array $peringatan = [];

    public ?int $detailRumahId = null;

    /** @var array<string, string> Isian jendela lengkap, kolom => nilai. */
    public array $isian = [];

    public $berkas = null;

    /** Satu SK PBG berlaku untuk banyak unit: salin ke unit lain se-blok yang masih kosong. */
    public bool $pbgSeBlok = false;

    /** Semua isian data legal: kolom => [label, jenis, panjang maksimum]. */
    public const ISIAN = [
        'pbg_nomor' => ['No. PBG', 'teks', 80],
        'pbg_tanggal' => ['Tanggal PBG', 'tanggal', null],
        'nib' => ['NIB', 'teks', 40],
        'luas_sertifikat' => ['Luas di sertifikat', 'angka', null],
        'nib_2' => ['NIB bidang kedua', 'teks', 80],
        'luas_sertifikat_2' => ['Luas bidang kedua di sertifikat', 'teks', 40],
        'nomor_sertifikat' => ['No. Sertifikat', 'teks', 60],
        'hgb_induk' => ['HGB Induk', 'teks', 60],
        'tanggal_terbit' => ['Tanggal terbit', 'tanggal', null],
        'nop_pbb' => ['NOP PBB', 'teks', 40],
        'ppjb_nomor' => ['No. PPJB', 'teks', 40],
        'ppat' => ['Notaris/PPAT', 'teks', 60],
        'ajb_nomor' => ['No. AJB', 'teks', 40],
        'ajb_tanggal' => ['Tanggal AJB', 'tanggal', null],
        'balik_nama_tanggal' => ['Tanggal balik nama', 'tanggal', null],
        'balik_nama_kode' => ['Kode balik nama', 'teks', 40],
        'catatan' => ['Catatan', 'teks', 500],
    ];

    /** Kartu ringkasan: kode => [judul, keterangan, warna]. Klik untuk menyaring. */
    public const RINGKASAN = [
        'belum_pbg' => ['Belum PBG', 'izin bangun', 'zinc'],
        'belum_sertifikat' => ['Belum sertifikat', 'NIB kosong', 'zinc'],
        'akad_belum_sertifikat' => ['Sudah akad', 'belum sertifikat', 'rose'],
        'akad_belum_ajb' => ['Sudah akad', 'belum AJB', 'amber'],
        'ajb_belum_balik_nama' => ['Sudah AJB', 'belum balik nama', 'amber'],
        'balik_nama' => ['Sudah balik nama', 'atas nama konsumen', 'emerald'],
    ];

    public function mount(): void
    {
        $this->proyekId = ProyekAktif::sinkron($this->proyekId);
    }

    #[On('active-proyek-changed')]
    public function syncProyek(int $proyekId): void
    {
        $this->proyekId = $proyekId;
        $this->resetPage();
    }

    protected function defaultSortBy(): ?string
    {
        return 'unit';
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['cari', 'filterNotaris', 'perPage'], true)) {
            $this->resetPage();
        }

        if (str_starts_with($property, 'isian.')) {
            $this->peringatan = [];
        }
    }

    public function pakaiTahap(string $kode): void
    {
        if (! array_key_exists($kode, self::RINGKASAN)) {
            return;
        }

        $this->tahap = $this->tahap === $kode ? '' : $kode;
        $this->resetPage();
    }

    // ───────────────────────── Jendela isian per unit ─────────────────────────

    /** Klik baris membuka jendela isian dulu — tidak langsung mengubah sel, supaya tidak terisi karena salah klik. */
    public function bukaDetail(int $rumahId): void
    {
        abort_unless($this->bolehLihat(), 403);

        $s = Sertifikat::where('rumah_id', $rumahId)->first();

        $this->resetErrorBag();
        $this->detailRumahId = $rumahId;
        $this->isian = collect(self::ISIAN)
            ->mapWithKeys(fn ($info, $kolom) => [$kolom => $s ? (string) self::teksIsian($kolom, $s->getAttribute($kolom)) : ''])
            ->all();
        $this->berkas = null;
        $this->pbgSeBlok = false;
        $this->peringatan = [];

        Flux::modal('detail-legal')->show();
    }

    public function simpanDetail(bool $abaikanPeringatan = false): void
    {
        abort_unless($this->bolehIsi(), 403);

        foreach (self::ISIAN as $kolom => $info) {
            $this->isian[$kolom] = self::normalkan($kolom, $this->isian[$kolom] ?? '');
        }

        $aturan = collect(self::ISIAN)->mapWithKeys(fn ($info, $kolom) => ["isian.$kolom" => self::aturan($kolom)])->all();
        $label = collect(self::ISIAN)->mapWithKeys(fn ($info, $kolom) => ["isian.$kolom" => strtolower($info[0])])->all();

        $this->validate($aturan + ['berkas' => ['nullable', 'file', 'max:5120', 'mimes:pdf,jpg,jpeg,png']], [], $label + ['berkas' => 'berkas sertifikat']);

        $rumah = Rumah::with('sprAktif')->findOrFail($this->detailRumahId);
        $isi = collect(self::ISIAN)->mapWithKeys(fn ($info, $kolom) => [$kolom => $this->isian[$kolom] !== '' ? $this->isian[$kolom] : null])->all();

        if (! $abaikanPeringatan) {
            $this->peringatan = $this->cekIsian($rumah, $isi);

            if ($this->peringatan !== []) {
                return;
            }
        }

        if ($this->berkas) {
            $isi['file_path'] = $this->berkas->store('sertifikat/'.$rumah->id, 'private');
            $isi['file_original_name'] = $this->berkas->getClientOriginalName();
        }

        $this->simpanIsian($rumah, $isi);
        $pesan = "Data sertifikat {$rumah->kode_unit} tersimpan.";

        if ($this->pbgSeBlok && filled($isi['pbg_nomor'])) {
            $sasaran = Rumah::where('proyek_id', $rumah->proyek_id)->where('blok', $rumah->blok)->where('id', '!=', $rumah->id)
                ->with('sertifikat')->get()
                ->filter(fn (Rumah $r) => blank($r->sertifikat?->pbg_nomor));

            foreach ($sasaran as $r) {
                $this->simpanIsian($r, ['pbg_nomor' => $isi['pbg_nomor'], 'pbg_tanggal' => $isi['pbg_tanggal']]);
            }

            $pesan .= " PBG ikut diisi untuk {$sasaran->count()} unit lain di blok {$rumah->blok}.";
        }

        Flux::modal('detail-legal')->close();
        $this->reset(['detailRumahId', 'isian', 'berkas', 'pbgSeBlok', 'peringatan']);
        Flux::toast(variant: 'success', text: $pesan);
    }

    // ───────────────────────── Unduhan ─────────────────────────

    public function unduhBerkas(int $sertifikatId): mixed
    {
        abort_unless($this->bolehLihat(), 403);

        $s = Sertifikat::findOrFail($sertifikatId);
        abort_unless($s->file_path && Storage::disk('private')->exists($s->file_path), 404);

        return Storage::disk('private')->download($s->file_path, $s->file_original_name ?? 'sertifikat.pdf');
    }

    /** Excel dengan susunan yang sama seperti berkas "DATA PERUM …" kiriman tim legal. */
    public function unduhExcel(): mixed
    {
        abort_unless($this->bolehLihat(), 403);

        $export = new DataLegalExport(Proyek::findOrFail($this->proyekId));
        $buku = $export->spreadsheet();

        return response()->streamDownload(
            fn () => (new Xlsx($buku))->save('php://output'),
            $export->namaBerkas(),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    // ───────────────────────── Aturan & penyimpanan ─────────────────────────

    /** @return list<string> */
    private static function aturan(string $kolom): array
    {
        [, $jenis, $maks] = self::ISIAN[$kolom];

        return match ($jenis) {
            'tanggal' => ['nullable', 'date'],
            'angka' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            default => ['nullable', 'string', "max:$maks"],
        };
    }

    /** Teks dirapikan; luas menerima koma desimal ("60,5"). */
    private static function normalkan(string $kolom, ?string $nilai): string
    {
        $nilai = trim((string) $nilai);

        return self::ISIAN[$kolom][1] === 'angka' ? str_replace(',', '.', str_replace(' ', '', $nilai)) : $nilai;
    }

    /** Nilai tersimpan dalam bentuk yang diketik orang di isian. */
    private static function teksIsian(string $kolom, mixed $nilai): ?string
    {
        return match (true) {
            $nilai === null => null,
            $nilai instanceof DateTimeInterface => $nilai->format('Y-m-d'),
            self::ISIAN[$kolom][1] === 'angka' => self::teksLuas((float) $nilai),
            default => (string) $nilai,
        };
    }

    private static function teksLuas(float $luas): string
    {
        return rtrim(rtrim(number_format($luas, 2, ',', ''), '0'), ',');
    }

    /**
     * Hal yang patut dicek dulu sebelum disimpan, tapi bisa saja benar.
     *
     * @param  array<string, mixed>  $isi
     * @return list<string>
     */
    private function cekIsian(Rumah $rumah, array $isi): array
    {
        $pesan = [];

        foreach (['nomor_sertifikat', 'nib', 'nop_pbb'] as $kolom) {
            if (blank($isi[$kolom] ?? null)) {
                continue;
            }

            $kembar = Sertifikat::with('rumah:id,blok,nomor_unit')
                ->where($kolom, $isi[$kolom])->where('rumah_id', '!=', $rumah->id)->first();

            if ($kembar) {
                $pesan[] = self::ISIAN[$kolom][0]." {$isi[$kolom]} sudah tercatat di unit {$kembar->rumah?->kode_unit}.";
            }
        }

        foreach ($isi as $kolom => $nilai) {
            if (self::ISIAN[$kolom][1] === 'tanggal' && filled($nilai) && Carbon::parse($nilai)->isAfter(today())) {
                $pesan[] = self::ISIAN[$kolom][0].' '.Carbon::parse($nilai)->format('d/m/Y').' belum terjadi.';
            }
        }

        // Urutannya: akad → AJB → balik nama. Dicek dengan isian lain yang sudah tersimpan.
        $tersimpan = Sertifikat::where('rumah_id', $rumah->id)->first();
        $tanggal = fn (string $kolom) => array_key_exists($kolom, $isi)
            ? (filled($isi[$kolom]) ? Carbon::parse($isi[$kolom]) : null)
            : $tersimpan?->getAttribute($kolom);
        $akad = $rumah->sprAktif?->tgl_akad;
        $ajb = $tanggal('ajb_tanggal');
        $balikNama = $tanggal('balik_nama_tanggal');

        if ($ajb && $akad && $ajb->lt($akad)) {
            $pesan[] = 'Tanggal AJB '.$ajb->format('d/m/Y').' lebih awal dari akad '.$akad->format('d/m/Y').'.';
        }

        if ($balikNama && $ajb && $balikNama->lt($ajb)) {
            $pesan[] = 'Tanggal balik nama '.$balikNama->format('d/m/Y').' lebih awal dari AJB '.$ajb->format('d/m/Y').'.';
        }

        return $pesan;
    }

    /**
     * Simpan isian satu unit. Baris sertifikat dibuat bila belum ada.
     *
     * @param  array<string, mixed>  $isi
     */
    private function simpanIsian(Rumah $rumah, array $isi): void
    {
        DB::transaction(function () use ($rumah, $isi) {
            $s = Sertifikat::where('rumah_id', $rumah->id)->lockForUpdate()->first()
                ?? new Sertifikat(['rumah_id' => $rumah->id]);

            $sudahTerbit = $s->exists && $s->sudahTerbit();
            $sebelum = $this->cuplikan($s);

            $s->fill($isi + ['updated_by_user_id' => Auth::id()])->save();
            $s->setRelation('rumah', $rumah);

            // Pengisian nomor pertama dicatat sebagai terbitnya sertifikat; sesudah
            // itu yang dicatat cuma selisihnya.
            if (! $sudahTerbit && $s->sudahTerbit()) {
                BusinessActivityLogger::sertifikatTerbit($s);
            } else {
                BusinessActivityLogger::sertifikatDiperbarui($s, $this->selisih($sebelum, $this->cuplikan($s->fresh())));
            }
        });
    }

    /** @return array<string, string> */
    private function cuplikan(Sertifikat $s): array
    {
        $hasil = collect(self::ISIAN)->mapWithKeys(function ($info, $kolom) use ($s) {
            $nilai = $s->getAttribute($kolom);

            return [$info[0] => match (true) {
                $nilai === null => '',
                $nilai instanceof DateTimeInterface => $nilai->format('d/m/Y'),
                $info[1] === 'angka' => self::teksLuas((float) $nilai),
                default => (string) $nilai,
            }];
        })->all();

        return $hasil + ['Berkas sertifikat' => (string) $s->file_original_name];
    }

    /**
     * @param  array<string, string>  $sebelum
     * @param  array<string, string>  $sesudah
     * @return array<string, array{0: string, 1: string}>
     */
    private function selisih(array $sebelum, array $sesudah): array
    {
        $beda = [];

        foreach ($sesudah as $label => $baru) {
            $lama = $sebelum[$label] ?? '';

            if ($lama !== $baru) {
                $beda[$label] = [$lama !== '' ? $lama : '—', $baru !== '' ? $baru : '—'];
            }
        }

        return $beda;
    }

    private function bolehLihat(): bool
    {
        return (bool) Auth::user()?->canAny(['legal.lihat', 'legal.pengajuan.kelola', 'legal.sertifikat.kelola', 'legal.serahterima.kelola']);
    }

    private function bolehIsi(): bool
    {
        return (bool) Auth::user()?->can('legal.sertifikat.kelola');
    }

    // ───────────────────────── Data tabel ─────────────────────────

    private function queryDasar(): Builder
    {
        $q = Rumah::query()->where('rumah.proyek_id', $this->proyekId ?? 0);

        if (($cari = trim($this->cari)) !== '') {
            // Kolom Unit menampilkan "AD-18", bentuk gabungan yang tidak ada di
            // basis data — justru itu yang biasanya diketik orang.
            $gabungan = preg_match('/^(.+?)\s*-\s*(.+)$/', $cari, $m) ? [trim($m[1]), trim($m[2])] : null;

            $q->where(function ($qq) use ($cari, $gabungan) {
                $qq->where('blok', 'like', "%$cari%")
                    ->orWhereHas('sertifikat', fn ($s) => $s->where(function ($x) use ($cari) {
                        foreach (['nomor_sertifikat', 'nib', 'nib_2', 'pbg_nomor', 'nop_pbb', 'ppjb_nomor', 'ajb_nomor'] as $kolom) {
                            $x->orWhere($kolom, 'like', "%$cari%");
                        }
                    }))
                    ->orWhereHas('sprAktif.prospectCustomer', fn ($p) => $p->where('nama_lengkap', 'like', "%$cari%"))
                    ->orWhere(fn ($u) => $u->cariKodeUnit($cari));

                if ($gabungan) {
                    $qq->orWhere(fn ($x) => $x->where('blok', 'like', $gabungan[0])
                        ->where('nomor_unit', 'like', Rumah::normalCari($gabungan[1])));
                }
            });
        }

        if ($this->filterNotaris !== '') {
            $q->whereHas('sertifikat', fn ($s) => $s->where('ppat', $this->filterNotaris));
        }

        return $q;
    }

    private function terapkanTahap(Builder $q, string $kode): Builder
    {
        $terbit = fn ($s) => $s->where(fn ($x) => $x->whereNotNull('nomor_sertifikat')->orWhereNotNull('nib'));
        $ajb = fn ($s) => $s->where(fn ($x) => $x->whereNotNull('ajb_tanggal')->orWhereNotNull('ajb_nomor'));
        $akad = fn ($s) => $s->where('spr.status', 'akad');

        return match ($kode) {
            'belum_pbg' => $q->whereDoesntHave('sertifikat', fn ($s) => $s->whereNotNull('pbg_nomor')),
            'belum_sertifikat' => $q->whereDoesntHave('sertifikat', $terbit),
            'akad_belum_sertifikat' => $q->whereDoesntHave('sertifikat', $terbit)->whereHas('sprAktif', $akad),
            'akad_belum_ajb' => $q->whereDoesntHave('sertifikat', $ajb)->whereHas('sprAktif', $akad),
            'ajb_belum_balik_nama' => $q->whereHas('sertifikat', fn ($s) => $ajb($s)->whereNull('balik_nama_tanggal')),
            'balik_nama' => $q->whereHas('sertifikat', fn ($s) => $s->whereNotNull('balik_nama_tanggal')),
            default => $q,
        };
    }

    /** @return array<string, callable> */
    private function kolomUrut(): array
    {
        $legal = fn (string $kolom) => fn ($q, string $arah) => $q->orderBy(
            Sertifikat::select($kolom)->whereColumn('sertifikat.rumah_id', 'rumah.id')->limit(1), $arah);

        return [
            // Nomor unit disimpan sebagai teks: diurutkan per panjang dulu supaya AE-9 tidak mendahului AE-10.
            'unit' => fn ($q, string $arah) => $q->orderBy('blok', $arah)
                ->orderBy(DB::raw('LENGTH(nomor_unit)'), $arah)
                ->orderBy('nomor_unit', $arah),
            'konsumen' => fn ($q, string $arah) => $q->orderBy(ProspectCustomer::select('prospect_customer.nama_lengkap')
                ->join('spr', 'spr.prospect_customer_id', '=', 'prospect_customer.id')
                ->whereColumn('spr.rumah_id', 'rumah.id')->whereIn('spr.status', ['approved', 'akad'])
                ->orderByDesc('spr.id')->limit(1), $arah),
            'akad' => fn ($q, string $arah) => $q->orderBy(Spr::select('tgl_akad')
                ->whereColumn('spr.rumah_id', 'rumah.id')->whereIn('spr.status', ['approved', 'akad'])
                ->orderByDesc('spr.id')->limit(1), $arah),
            'ajb' => $legal('ajb_tanggal'),
            'balik_nama' => $legal('balik_nama_tanggal'),
        ];
    }

    public function with(): array
    {
        if (! $this->proyekId) {
            return ['units' => null, 'ringkasan' => [], 'notarisList' => collect()];
        }

        $dasar = $this->queryDasar();

        $q = (clone $dasar)->with([
            'tipeRumah:id,luas_tanah',
            'sertifikat',
            // Kolom relasi latestOfMany sengaja tidak dibatasi — lihat catatan di arsip lama.
            'sprAktif',
            'sprAktif.prospectCustomer:id,nama_lengkap',
            'sprAktif.pemberkasan:id,spr_id,bank_kode',
        ]);

        $this->terapkanTahap($q, $this->tahap);
        $this->applySort($q, $this->kolomUrut());
        $q->orderBy('rumah.id');

        return [
            'units' => $q->paginate((int) $this->perPage),
            'ringkasan' => collect(self::RINGKASAN)
                ->map(fn ($info, $kode) => $this->terapkanTahap(clone $dasar, $kode)->count())
                ->all(),
            'notarisList' => Sertifikat::whereHas('rumah', fn ($r) => $r->where('proyek_id', $this->proyekId))
                ->whereNotNull('ppat')->distinct()->orderBy('ppat')->pluck('ppat'),
        ];
    }
}; ?>

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">
        {{-- HEADER --}}
        <div class="mb-5 flex items-center gap-3">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-teal-500 to-teal-700 text-white shadow-sm">
                <flux:icon.document-check class="size-6" />
            </div>
            <flux:heading size="xl" class="whitespace-nowrap">{{ __('Data Sertifikat') }}</flux:heading>
            @if ($proyekId)
                <flux:button wire:click="unduhExcel" icon="arrow-down-tray" size="sm" class="ms-auto">
                    {{ __('Unduh Excel') }}
                </flux:button>
            @endif
        </div>

        @if (! $proyekId)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                Pilih proyek dulu di picker "Proyek Aktif" pada sidebar kiri untuk menampilkan data sertifikat.
            </div>
        @else
            @php
                $warnaAngka = [
                    'zinc' => 'text-zinc-800 dark:text-zinc-200',
                    'emerald' => 'text-emerald-700 dark:text-emerald-400',
                    'rose' => 'text-rose-700 dark:text-rose-400',
                    'amber' => 'text-amber-700 dark:text-amber-400',
                ];
            @endphp

            {{-- RINGKASAN — kartu sama lebar (di HP digeser ke samping); klik untuk menyaring, klik lagi untuk melepas --}}
            <div class="-mx-4 mb-4 flex snap-x scroll-px-4 gap-3 overflow-x-auto px-4 pb-1 sm:mx-0 sm:grid sm:grid-cols-3 sm:overflow-visible sm:px-0 sm:pb-0 xl:grid-cols-6">
                @foreach ($this::RINGKASAN as $kode => [$judul, $keterangan, $warna])
                    @php
                        $aktif = $tahap === $kode;
                        $jumlah = $ringkasan[$kode] ?? 0;
                    @endphp
                    <button type="button" wire:click="pakaiTahap('{{ $kode }}')"
                            @class([
                                'flex w-36 shrink-0 snap-start flex-col rounded-xl border bg-white p-4 text-left transition sm:w-auto dark:bg-zinc-900',
                                'border-zinc-900 ring-1 ring-zinc-900 dark:border-white dark:ring-white' => $aktif,
                                'border-zinc-200 hover:border-zinc-400 dark:border-zinc-700 dark:hover:border-zinc-500' => ! $aktif,
                            ])>
                        <span class="text-xs font-semibold text-zinc-800 dark:text-zinc-200">{{ $judul }}</span>
                        <span class="text-[11px] text-zinc-500">{{ $keterangan }}</span>
                        <span @class([
                            'mt-auto pt-3 font-mono text-2xl font-bold tabular-nums',
                            $warnaAngka[$warna] => $jumlah > 0,
                            'text-zinc-300 dark:text-zinc-600' => $jumlah === 0,
                        ])>{{ $jumlah }}</span>
                    </button>
                @endforeach
            </div>

            {{-- SARINGAN --}}
            <div class="mb-4 grid grid-cols-2 gap-2 rounded-lg border border-zinc-200 bg-white p-4 sm:flex sm:flex-wrap sm:items-center sm:gap-3 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="col-span-2 sm:min-w-64 sm:flex-1">
                    <flux:input wire:model.live.debounce.300ms="cari" placeholder="Cari unit, konsumen, NIB, PBG, NOP, akta…" icon="magnifying-glass" />
                </div>
                <div class="sm:min-w-44">
                    <flux:select wire:model.live="filterNotaris" size="sm">
                        <flux:select.option value="">Semua notaris</flux:select.option>
                        @foreach ($notarisList as $n)
                            <flux:select.option value="{{ $n }}">{{ $n }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <div class="sm:w-32">
                    <flux:select wire:model.live="perPage" size="sm">
                        <flux:select.option value="50">50 baris</flux:select.option>
                        <flux:select.option value="100">100 baris</flux:select.option>
                        <flux:select.option value="300">300 baris</flux:select.option>
                    </flux:select>
                </div>
            </div>

            {{-- TABEL — kolom Unit dibekukan; di layar lebar Konsumen ikut dibekukan. Klik baris membuka jendela isian. --}}
            @php
                $latarBeku = 'bg-white group-hover:bg-teal-50 dark:bg-zinc-900 dark:group-hover:bg-teal-950';
                $bekuUnit = 'sticky left-0 z-10 w-24 min-w-24 max-w-24 max-md:shadow-[inset_-1px_0_0_var(--color-zinc-300)] dark:max-md:shadow-[inset_-1px_0_0_var(--color-zinc-600)]';
                $bekuKonsumen = 'md:sticky md:left-24 md:z-10 w-44 min-w-44 max-w-44 md:shadow-[inset_-1px_0_0_var(--color-zinc-300)] dark:md:shadow-[inset_-1px_0_0_var(--color-zinc-600)]';
                $tglPendek = fn ($d) => $d?->format('d/m/y');
                $isianInfo = $this::ISIAN;
                $luasTeks = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
                $garisTahap = 'border-l border-zinc-300 dark:border-zinc-600';
                // Enam tahap, berurutan seperti perjalanan dokumen satu unit.
                $tahapan = [
                    ['PBG', 1], ['Sertifikat', 2], ['PBB', 1], ['Akad & PPJB', 3], ['AJB', 1], ['Balik Nama', 1],
                ];
            @endphp
            <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-xs">
                        <thead>
                            <tr class="border-b border-zinc-200 bg-zinc-100 text-center text-[10px] font-bold uppercase text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                                <th colspan="2" class="bg-zinc-100 px-3 py-1.5 md:sticky md:left-0 md:z-10 dark:bg-zinc-800 md:shadow-[inset_-1px_0_0_var(--color-zinc-300)] dark:md:shadow-[inset_-1px_0_0_var(--color-zinc-600)]">Unit</th>
                                @foreach ($tahapan as $n => [$judulTahap, $lebar])
                                    <th colspan="{{ $lebar }}" class="{{ $garisTahap }} whitespace-nowrap px-3 py-1.5">
                                        <span class="me-1 inline-flex size-4 items-center justify-center rounded-full bg-zinc-300 text-[9px] text-zinc-700 dark:bg-zinc-600 dark:text-zinc-200">{{ $n + 1 }}</span>{{ $judulTahap }}
                                    </th>
                                @endforeach
                            </tr>
                            <tr class="border-b border-zinc-200 bg-zinc-50 text-left text-[10px] font-semibold uppercase text-zinc-500 dark:border-zinc-700 dark:bg-zinc-800">
                                <th class="{{ $bekuUnit }} bg-zinc-50 px-3 py-2.5 dark:bg-zinc-800">
                                    <button type="button" wire:click="sort('unit')" class="inline-flex items-center gap-1 uppercase hover:text-zinc-800 dark:hover:text-white">
                                        Unit
                                        @if (($sortBy ?: 'unit') !== 'unit')
                                            <flux:icon.chevron-up-down class="size-3 opacity-40" />
                                        @elseif ($sortBy && $sortDir === 'desc')
                                            <flux:icon.chevron-down class="size-3" />
                                        @else
                                            <flux:icon.chevron-up class="size-3" />
                                        @endif
                                    </button>
                                </th>
                                <x-th-urut field="konsumen" :sort-by="$sortBy" :sort-dir="$sortDir" class="{{ $bekuKonsumen }} bg-zinc-50 dark:bg-zinc-800">Konsumen</x-th-urut>
                                <th class="{{ $garisTahap }} px-3 py-2.5">No. / Tgl</th>
                                <th class="{{ $garisTahap }} px-3 py-2.5">NIB</th>
                                <th class="px-3 py-2.5 text-right">Luas</th>
                                <th class="{{ $garisTahap }} px-3 py-2.5">NOP</th>
                                <x-th-urut field="akad" :sort-by="$sortBy" :sort-dir="$sortDir" class="{{ $garisTahap }}">Akad</x-th-urut>
                                <th class="px-3 py-2.5">No. PPJB</th>
                                <th class="px-3 py-2.5">Notaris</th>
                                <x-th-urut field="ajb" :sort-by="$sortBy" :sort-dir="$sortDir" class="{{ $garisTahap }}">No. / Tgl</x-th-urut>
                                <x-th-urut field="balik_nama" :sort-by="$sortBy" :sort-dir="$sortDir" class="{{ $garisTahap }}">Tgl</x-th-urut>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($units as $r)
                                @php
                                    $s = $r->sertifikat;
                                    $spr = $r->sprAktif;
                                    $luasTanah = (float) ($r->tipeRumah?->luas_tanah ?? 0);
                                @endphp
                                <tr wire:key="u-{{ $r->id }}" wire:click="bukaDetail({{ $r->id }})" title="Buka data sertifikat {{ $r->kode_unit }}"
                                    class="group cursor-pointer align-top hover:bg-teal-50 dark:hover:bg-teal-950">
                                    <td class="{{ $bekuUnit }} {{ $latarBeku }} whitespace-nowrap px-3 py-2 font-mono font-semibold">
                                        {{ $r->kode_unit }}
                                    </td>
                                    <td class="{{ $bekuKonsumen }} {{ $latarBeku }} px-3 py-2">
                                        <span class="line-clamp-2">{{ $spr?->prospectCustomer?->nama_lengkap ?? '—' }}</span>
                                    </td>

                                    @foreach (['pbg_nomor' => $garisTahap, 'nib' => $garisTahap, 'luas_sertifikat' => 'text-right', 'nop_pbb' => $garisTahap] as $k => $tambahan)
                                        @include('pages::perizinan._sel-legal')
                                    @endforeach

                                    {{-- Akad dibaca dari SPR, bukan diisi di sini. --}}
                                    <td class="{{ $garisTahap }} whitespace-nowrap px-3 py-2">
                                        @if ($spr?->tgl_akad)
                                            <span class="block tabular-nums">{{ $tglPendek($spr->tgl_akad) }}</span>
                                        @else
                                            <span class="text-zinc-400">—</span>
                                        @endif
                                        @if ($spr && $spr->jenis_pembayaran !== 'kpr')
                                            <span class="block text-[10px] text-zinc-500">Tunai</span>
                                        @elseif ($spr?->pemberkasan?->bank_kode)
                                            <span class="block font-mono text-[10px] text-zinc-500">{{ $spr->pemberkasan->bank_kode }}</span>
                                        @endif
                                    </td>

                                    @foreach (['ppjb_nomor' => '', 'ppat' => '', 'ajb_nomor' => $garisTahap, 'balik_nama_tanggal' => $garisTahap] as $k => $tambahan)
                                        @include('pages::perizinan._sel-legal')
                                    @endforeach
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="11" class="px-3 py-12 text-center text-sm italic text-zinc-400">
                                        {{ $cari !== '' || $tahap !== '' || $filterNotaris !== '' ? 'Tidak ada unit yang cocok dengan saringan.' : 'Belum ada unit di proyek ini.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="mt-3">{{ $units->links() }}</div>
        @endif

        {{-- JENDELA ISIAN PER UNIT --}}
        <flux:modal name="detail-legal" class="w-full md:w-2xl">
            @if ($detailRumahId)
                @php
                    $du = \App\Models\Master\Rumah::with(['tipeRumah:id,luas_tanah', 'sertifikat', 'sprAktif.prospectCustomer:id,nama_lengkap', 'sprAktif.pemberkasan:id,spr_id,bank_kode'])->find($detailRumahId);
                    $ds = $du?->sertifikat;
                    $dspr = $du?->sprAktif;
                    $bolehIsiDetail = auth()->user()?->can('legal.sertifikat.kelola');
                    $luasMaster = (float) ($du?->tipeRumah?->luas_tanah ?? 0);
                    $bankAkad = $dspr?->jenis_pembayaran && $dspr->jenis_pembayaran !== 'kpr' ? 'Tunai' : $dspr?->pemberkasan?->bank_kode;
                    // Enam tahap: [judul, isian utama, isian yang dilipat, keterangan dari sistem].
                    $bagian = [
                        ['PBG (izin bangun)', ['pbg_nomor', 'pbg_tanggal'], [], null],
                        ['Sertifikat', ['nib', 'luas_sertifikat', 'nib_2', 'luas_sertifikat_2'], ['nomor_sertifikat', 'hgb_induk', 'tanggal_terbit'],
                            $luasMaster > 0 ? 'Luas tanah '.rtrim(rtrim(number_format($luasMaster, 2, ',', ''), '0'), ',').' m² (master)' : null],
                        ['PBB', ['nop_pbb'], [], null],
                        ['Akad & PPJB', ['ppjb_nomor', 'ppat'], [],
                            'Akad '.($dspr?->tgl_akad?->format('d/m/Y') ?? 'belum').($bankAkad ? ' · '.$bankAkad : '').' (SPR)'],
                        ['AJB', ['ajb_nomor', 'ajb_tanggal'], [], null],
                        ['Balik nama', ['balik_nama_tanggal', 'balik_nama_kode'], [], null],
                    ];
                @endphp
                <form wire:submit="simpanDetail" class="space-y-5">
                    <div>
                        <flux:heading size="lg">Data sertifikat {{ $du?->kode_unit }}</flux:heading>
                        <flux:subheading>{{ $dspr?->prospectCustomer?->nama_lengkap ?? 'Belum ada konsumen' }}</flux:subheading>
                    </div>

                    <div class="space-y-3">
                        @foreach ($bagian as $n => [$judulBagian, $isianUtama, $isianLipat, $infoSistem])
                            <section class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                                <div class="mb-4 flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                    <h3 class="flex items-center gap-2 text-sm font-semibold text-zinc-800 dark:text-zinc-100">
                                        <span class="inline-flex size-5 items-center justify-center rounded-full bg-zinc-200 text-[10px] font-bold text-zinc-700 dark:bg-zinc-700 dark:text-zinc-200">{{ $n + 1 }}</span>
                                        {{ $judulBagian }}
                                    </h3>
                                    @if ($infoSistem)
                                        <span class="text-xs text-zinc-500">{{ $infoSistem }}</span>
                                    @endif
                                </div>

                                <fieldset @disabled(! $bolehIsiDetail) class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    @foreach ($isianUtama as $k)
                                        @php [$labelIsian, $jenisIsian] = $this::ISIAN[$k]; @endphp
                                        <flux:input wire:model="isian.{{ $k }}" :label="$labelIsian"
                                                    :type="$jenisIsian === 'tanggal' ? 'date' : 'text'"
                                                    :inputmode="$jenisIsian === 'angka' ? 'decimal' : null"
                                                    :class:input="$jenisIsian === 'teks' ? 'font-mono' : null" />
                                    @endforeach
                                </fieldset>

                                @if ($n === 0 && $bolehIsiDetail)
                                    <div class="mt-4">
                                        <flux:checkbox wire:model="pbgSeBlok" label="Pakai juga untuk unit lain di blok {{ $du?->blok }} yang PBG-nya masih kosong" />
                                    </div>
                                @endif

                                @if ($isianLipat)
                                    @php $adaIsiLain = collect($isianLipat)->contains(fn ($k) => filled($isian[$k] ?? '')); @endphp
                                    <div x-data="{ buka: @js($adaIsiLain) }" class="mt-4">
                                        <button type="button" x-on:click="buka = ! buka"
                                                class="inline-flex items-center gap-1 text-xs font-semibold text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100">
                                            <flux:icon.chevron-right class="size-3.5 transition-transform" x-bind:class="buka && 'rotate-90'" />
                                            Isian lain
                                            <span class="font-normal text-zinc-400">— no. sertifikat, HGB induk, tanggal terbit</span>
                                        </button>
                                        <fieldset x-show="buka" x-cloak @disabled(! $bolehIsiDetail) class="mt-3 grid grid-cols-1 gap-4 sm:grid-cols-2">
                                            @foreach ($isianLipat as $k)
                                                @php [$labelIsian, $jenisIsian] = $this::ISIAN[$k]; @endphp
                                                <flux:input wire:model="isian.{{ $k }}" :label="$labelIsian"
                                                            :type="$jenisIsian === 'tanggal' ? 'date' : 'text'"
                                                            :class:input="$jenisIsian === 'teks' ? 'font-mono' : null" />
                                            @endforeach
                                        </fieldset>
                                    </div>
                                @endif

                                @if ($judulBagian === 'Sertifikat')
                                    <div class="mt-4 space-y-1.5 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                                        <flux:label>Berkas sertifikat (PDF/JPG, maks 5 MB)</flux:label>
                                        @if ($ds?->file_path)
                                            <div class="flex items-center gap-2 text-xs">
                                                <flux:icon.paper-clip class="size-4 text-zinc-500" />
                                                <button type="button" wire:click="unduhBerkas({{ $ds->id }})" class="text-blue-700 underline underline-offset-2 dark:text-blue-400">{{ $ds->file_original_name }}</button>
                                            </div>
                                        @endif
                                        @if ($bolehIsiDetail)
                                            <input type="file" wire:model="berkas" accept=".pdf,.jpg,.jpeg,.png"
                                                   class="block w-full text-sm text-zinc-600 file:mr-3 file:rounded-md file:border-0 file:bg-zinc-900 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-white hover:file:bg-zinc-700 dark:text-zinc-300 dark:file:bg-white dark:file:text-zinc-900" />
                                            <div wire:loading wire:target="berkas" class="text-xs text-zinc-500">Mengunggah…</div>
                                            @if ($berkas)
                                                <div wire:loading.remove wire:target="berkas" class="text-xs text-emerald-700 dark:text-emerald-400">{{ $berkas->getClientOriginalName() }} siap disimpan{{ $ds?->file_path ? ' — menggantikan berkas lama' : '' }}.</div>
                                            @endif
                                            <flux:error name="berkas" />
                                        @elseif (! $ds?->file_path)
                                            <p class="text-xs text-zinc-400">Belum ada berkas.</p>
                                        @endif
                                    </div>
                                @endif
                            </section>
                        @endforeach

                        <fieldset @disabled(! $bolehIsiDetail)>
                            <flux:textarea wire:model="isian.catatan" label="Catatan" rows="2" />
                        </fieldset>
                    </div>

                    @if ($peringatan)
                        <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 text-xs text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                            @foreach ($peringatan as $pesan)
                                <p>{{ $pesan }}</p>
                            @endforeach
                        </div>
                    @endif

                    <div class="flex justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ $bolehIsiDetail ? 'Batal' : 'Tutup' }}</flux:button>
                        </flux:modal.close>
                        @if ($bolehIsiDetail)
                            @if ($peringatan)
                                <flux:button type="button" variant="primary" wire:click="simpanDetail(true)">Tetap simpan</flux:button>
                            @else
                                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="simpanDetail,berkas">Simpan</flux:button>
                            @endif
                        @endif
                    </div>
                </form>
            @endif
        </flux:modal>
    </div>
</section>
