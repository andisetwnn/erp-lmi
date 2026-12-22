<?php

use App\Exports\MatrixSistemExport;
use App\Livewire\Concerns\Sortable;
use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Matrix\MatrixImport;
use App\Models\Matrix\MatrixUnit;
use App\Services\MatrixSistemService;
use App\Support\ProyekAktif;
use Illuminate\Support\Collection;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Laporan Matrix — laporan Monitoring Akad yang disusun dari data ERP, bukan
 * dari berkas Excel Admin KPR. Dibuat terpisah dulu (2 Des 2026) untuk dibandingkan
 * dengan laporan unggahan; sejak 14 Des 2026 menjadi satu-satunya laporan Matrix.
 */
new #[Title('Laporan Matrix')] class extends Component
{
    use Sortable;

    #[Url(as: 'proyek')]
    public ?int $proyekId = null;

    /** mikro | makro | non-lot | akad */
    #[Url(as: 'tab')]
    public string $tab = 'mikro';

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $seksi = '';

    #[Url(as: 'min')]
    public string $progMin = '';

    #[Url(as: 'max')]
    public string $progMax = '';

    #[Url(as: 'blok')]
    public string $blok = '';

    #[Url(as: 'tipe')]
    public string $tipe = '';

    /** Marketing — ikut tab dan rentang progres; berbeda dari kotak cari yang lintas tab. */
    #[Url(as: 'sales')]
    public string $sales = '';

    /** Sumber lead konsumen (16 Des 2026) — seperti Sales, ikut tab dan rentang progres. */
    #[Url(as: 'sumber')]
    public string $sumber = '';

    /** KPR | CASH */
    #[Url(as: 'bayar')]
    public string $caraBayar = '';

    /** Kode bank KPR dari Pemberkasan. */
    #[Url(as: 'bank')]
    public string $bank = '';

    /** Nama promo SPR; "-" = tanpa promo. */
    #[Url(as: 'promo')]
    public string $promo = '';

    public const TANPA_PROMO = '-';

    /** Rentang progres bawaan tiap tab — Makro di bawah 80% sejak 22 Des 2026 (lihat MatrixSistemService::TAB). */
    public const BAWAAN_PERSEN = [
        'mikro' => MatrixSistemService::TAB['mikro']['rentang'],
        'makro' => MatrixSistemService::TAB['makro']['rentang'],
        'non-lot' => MatrixSistemService::TAB['non-lot']['rentang'],
        'akad' => MatrixSistemService::TAB['akad']['rentang'],
    ];

    /** tabel | tahap | excel — Per Tahap dan Excel menyusun data yang sama seperti lembar berkas Matrix. */
    #[Url(as: 'tampilan')]
    public string $tampilan = 'tabel';

    /** Kolom yang boleh diurutkan; nilai `sort` di alamat halaman di luar daftar ini diabaikan. */
    private const KOLOM_URUT = [
        'nama', 'unit', 'seksi', 'progres', 'sales', 'sumber', 'tipe', 'lot', 'subcon', 'tanggal',
        'total_harga_jual', 'total_um', 'biaya_tambahan', 'akumulasi_um', 'bt_masuk', 'persen_um', 'sisa_um', 'promo',
        'bm', 'wcr', 'sp3k', 'exp_sp3k', 'lpa', 'rencana_akad',
    ];

    /** @var Collection<int, MatrixUnit>|null */
    private ?Collection $semua = null;

    public function mount(): void
    {
        $this->proyekId = ProyekAktif::sinkron($this->proyekId);

        if ($this->progMin === '' && $this->progMax === '') {
            $this->pasangBawaanPersen();
        }
    }

    #[On('active-proyek-changed')]
    public function syncProyek(int $proyekId): void
    {
        $this->proyekId = $proyekId;
        $this->reset('seksi', 'blok', 'tipe');
    }

    public function pilihTampilan(string $tampilan): void
    {
        $this->tampilan = in_array($tampilan, ['tahap', 'excel'], true) ? $tampilan : 'tabel';
    }

    public function pilihTab(string $tab): void
    {
        if (! array_key_exists($tab, self::BAWAAN_PERSEN)) {
            return;
        }

        $this->tab = $tab;
        $this->reset('seksi', 'blok', 'tipe');
        $this->pasangBawaanPersen();
    }

    private function pasangBawaanPersen(): void
    {
        [$this->progMin, $this->progMax] = self::BAWAAN_PERSEN[$this->tab] ?? ['', ''];
    }

    public function bersihkan(): void
    {
        $this->reset('search', 'seksi', 'progMin', 'progMax', 'blok', 'tipe', 'sales', 'sumber', 'caraBayar', 'bank', 'promo');
    }

    /** Hapus satu filter dari label "Aktif"; rentang progres kembali ke bawaan tab. */
    public function hapusFilter(string $nama): void
    {
        match ($nama) {
            'progres' => $this->pasangBawaanPersen(),
            'seksi', 'sales', 'sumber', 'promo', 'blok', 'tipe', 'caraBayar', 'bank' => $this->reset($nama),
            default => null,
        };
    }

    private function progresDiubah(): bool
    {
        [$min, $maks] = self::BAWAAN_PERSEN[$this->tab] ?? ['', ''];

        return $this->pakaiFilterPersen() && ($this->progMin !== $min || $this->progMax !== $maks);
    }

    /** Filter di panel "Filter lainnya" yang sedang dipakai — angka di tombolnya. */
    public function jumlahFilterLain(): int
    {
        return count(array_filter([$this->sales !== '', $this->sumber !== '', $this->promo !== '', $this->blok !== '', $this->tipe !== '', $this->caraBayar !== '', $this->bank !== '']));
    }

    /**
     * Filter yang sedang dipakai, untuk label "Aktif" yang bisa dihapus satu per satu.
     *
     * @return list<array{nama: string, label: string}>
     */
    public function filterAktif(): array
    {
        $progres = ($this->progMin === '' ? '0' : $this->progMin).'–'.($this->progMax === '' ? '100' : $this->progMax).'%';

        return array_values(array_filter([
            $this->seksi !== '' ? ['nama' => 'seksi', 'label' => __('Status').': '.$this->seksi] : null,
            $this->sales !== '' ? ['nama' => 'sales', 'label' => __('Sales').': '.$this->sales] : null,
            $this->sumber !== '' ? ['nama' => 'sumber', 'label' => __('Sumber').': '.$this->sumber] : null,
            $this->promo !== '' ? ['nama' => 'promo', 'label' => __('Promo').': '.($this->promo === self::TANPA_PROMO ? __('Tanpa promo') : $this->promo)] : null,
            $this->progresDiubah() ? ['nama' => 'progres', 'label' => __('Progres').': '.$progres] : null,
            $this->blok !== '' ? ['nama' => 'blok', 'label' => __('Blok').': '.$this->blok] : null,
            $this->tipe !== '' ? ['nama' => 'tipe', 'label' => __('Tipe').': '.$this->tipe] : null,
            $this->caraBayar !== '' ? ['nama' => 'caraBayar', 'label' => __('Cara Bayar').': '.$this->caraBayar] : null,
            $this->bank !== '' ? ['nama' => 'bank', 'label' => __('Bank').': '.$this->bank] : null,
        ]));
    }

    public function pakaiSeksi(string $seksi): void
    {
        $this->seksi = $this->seksi === $seksi ? '' : $seksi;
    }

    /** Seluruh sheet sekaligus (Mikro, Makro A/B, Non Lot, Sudah Akad), seperti berkas Matrix Admin KPR. */
    public function unduhExcel(): mixed
    {
        $export = new MatrixSistemExport(Proyek::findOrFail($this->proyekId));
        $buku = $export->spreadsheet();

        return response()->streamDownload(
            fn () => (new Xlsx($buku))->save('php://output'),
            $export->namaBerkas(),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /** @return list<string> */
    public function kategoriDipakai(): array
    {
        return MatrixSistemService::TAB[$this->tab]['kategori'] ?? MatrixSistemService::TAB['mikro']['kategori'];
    }

    public function judul(): string
    {
        return match ($this->tab) {
            'makro' => __('Laporan Makro'),
            'non-lot' => __('Laporan Non Lot'),
            'akad' => __('Laporan Akad'),
            default => __('Laporan Mikro'),
        };
    }

    public function keterangan(): string
    {
        if ($this->tab === 'non-lot') {
            return __('Rekap unit yang belum masuk pengajuan LOT');
        }

        if ($this->tab === 'akad') {
            return __('Rekap unit yang akadnya sudah selesai');
        }

        return match (true) {
            [$this->progMin, $this->progMax] === MatrixSistemService::TAB['makro']['rentang'] => __('Rekap unit progres di bawah 80%'),
            $this->progMin !== '' && $this->progMax !== '' => __('Rekap unit progres :min–:maks%', [
                'min' => $this->progMin, 'maks' => $this->progMax,
            ]),
            $this->progMin !== '' => __('Rekap unit progres ≥ :min%', ['min' => $this->progMin]),
            $this->progMax !== '' => __('Rekap unit progres ≤ :maks%', ['maks' => $this->progMax]),
            default => __('Rekap seluruh unit, tanpa batas progres'),
        };
    }

    public function pakaiFilterPersen(): bool
    {
        return ! in_array($this->tab, ['non-lot', 'akad'], true);
    }

    public function adaFilter(): bool
    {
        return $this->search !== '' || $this->seksi !== '' || $this->progMin !== ''
            || $this->progMax !== '' || $this->blok !== '' || $this->tipe !== '' || $this->sales !== ''
            || $this->sumber !== '' || $this->caraBayar !== '' || $this->bank !== '' || $this->promo !== '';
    }

    /** @return Collection<int, MatrixUnit> */
    private function semua(): Collection
    {
        return $this->semua ??= $this->proyekId
            ? app(MatrixSistemService::class)->unit($this->proyekId)
            : collect();
    }

    /** Pencarian berlaku di semua tab — unit dicari tanpa harus tahu ada di tab mana. */
    public function mencariSemuaTab(): bool
    {
        return trim($this->search) !== '';
    }

    /** Semua saringan kecuali tahap — angka di kartu tetap menunjukkan sebarannya. */
    private function tanpaTahap(): Collection
    {
        $saringPersen = ! $this->mencariSemuaTab() && $this->pakaiFilterPersen() && ($this->progMin !== '' || $this->progMax !== '');
        $cari = mb_strtolower(trim($this->search));
        $cariUnit = Rumah::uraiKodeUnit($cari);

        return $this->semua()
            ->when(! $this->mencariSemuaTab(), fn ($c) => $c->whereIn('kategori', $this->kategoriDipakai()))
            ->when($this->blok !== '', fn ($c) => $c->where('blok', $this->blok))
            ->when($this->tipe !== '', fn ($c) => $c->where('tipe', $this->tipe))
            ->when($this->sales !== '', fn ($c) => $c->where('sales', $this->sales))
            ->when($this->sumber !== '', fn ($c) => $c->where('sumber', $this->sumber))
            ->when($this->promo !== '', fn ($c) => $this->promo === self::TANPA_PROMO
                ? $c->filter(fn (MatrixUnit $u) => blank($u->promo))
                // Satu unit bisa membawa lebih dari satu promo ("A + B"): cocok bila salah satunya.
                : $c->filter(fn (MatrixUnit $u) => in_array($this->promo, MatrixUnit::pecahPromo($u->promo), true)))
            ->when($this->caraBayar !== '', fn ($c) => $c->filter(fn (MatrixUnit $u) => $u->caraBayar() === $this->caraBayar))
            ->when($this->bank !== '', fn ($c) => $c->where('bank_ko', $this->bank))
            ->when($saringPersen, fn ($c) => $c->filter(fn (MatrixUnit $u) => MatrixSistemService::dalamRentang($u, $this->progMin, $this->progMax)))
            // Kotak cari khusus nama konsumen dan kode unit — itu yang lintas tab tanpa persen.
            // Marketing, tipe, dan blok punya pilihan sendiri yang tetap ikut tab dan persen.
            ->when($cari !== '', fn ($c) => $c->filter(fn (MatrixUnit $u) => str_contains(mb_strtolower($u->nama.' '.$u->kode_unit), $cari)
                || ($cariUnit && strtoupper((string) $u->blok) === $cariUnit[0]
                    && Rumah::normalNomorUnit($u->nomor_unit) === $cariUnit[1])));
    }

    private function urutkan(Collection $unit): Collection
    {
        if (! in_array($this->sortBy, self::KOLOM_URUT, true)) {
            return $unit->sortBy('urutan')->values();
        }

        $kunci = match ($this->sortBy) {
            'unit' => fn (MatrixUnit $u) => [$u->blok, (int) $u->nomor_unit],
            'seksi' => fn (MatrixUnit $u) => array_search($u->seksi, MatrixSistemService::URUTAN_TAHAP, true),
            default => fn (MatrixUnit $u) => $u->getAttribute($this->sortBy) instanceof DateTimeInterface
                ? $u->getAttribute($this->sortBy)->format('Y-m-d')
                : $u->getAttribute($this->sortBy),
        };

        return $unit->sortBy($kunci, SORT_REGULAR, $this->sortDir === 'desc')->values();
    }

    public function with(): array
    {
        $tanpaTahap = $this->tanpaTahap();
        $dariKategori = $this->semua()->whereIn('kategori', $this->kategoriDipakai());
        $unit = $this->urutkan($tanpaTahap->when($this->seksi !== '', fn ($c) => $c->where('seksi', $this->seksi)));
        $proyek = $this->tampilan !== 'tabel' && $this->proyekId ? Proyek::find($this->proyekId) : null;

        return [
            'unit' => $unit,
            // Per Tahap dan Excel: data yang sama dengan tabel, disusun seperti lembar berkas unduhan.
            'lembar' => $proyek ? (new MatrixSistemExport($proyek))->lembar(MatrixSistemExport::sheetUntukTab($this->tab), $unit) : null,
            'namaSheet' => MatrixSistemExport::sheetUntukTab($this->tab),
            'jumlahTahap' => $tanpaTahap->countBy('seksi'),
            'totalSemua' => $tanpaTahap->count(),
            'daftarBlok' => $dariKategori->pluck('blok')->filter()->unique()->sort()->values()->all(),
            'daftarTipe' => $dariKategori->pluck('tipe')->filter()->unique()->sort()->values()->all(),
            // Dari semua tab, supaya pilihan sales tetap berlaku saat pindah tab.
            'daftarSales' => $this->semua()->pluck('sales')->filter()->unique()->sort()->values()->all(),
            'daftarSumber' => $this->semua()->pluck('sumber')->filter()->unique()->sort()->values()->all(),
            'daftarPromo' => $this->semua()->flatMap(fn (MatrixUnit $u) => MatrixUnit::pecahPromo($u->promo))->unique()->sort()->values()->all(),
            'daftarBank' => $this->semua()->pluck('bank_ko')->filter()->unique()->sort()->values()->all(),
            'progresTeknik' => ProgresTeknikUnggahan::terakhir($this->proyekId),
            'unggahanMatrix' => MatrixImport::terakhir(),
        ];
    }
}; ?>

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">

        {{-- ===== HEADER ===== --}}
        <div class="mb-4 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-zinc-500">{{ __('Laporan Matrix') }}</p>
                <flux:heading size="xl" class="mt-1">{{ $this->judul() }}</flux:heading>
                <flux:subheading>{{ $this->keterangan() }}</flux:subheading>
            </div>

            <div class="flex flex-col gap-2 text-xs text-zinc-500 sm:items-end sm:text-right">
                @if ($proyekId)
                    <flux:button wire:click="unduhExcel" icon="arrow-down-tray" size="sm">{{ __('Unduh Excel') }}</flux:button>
                @endif
                <div>
                <div class="font-semibold text-zinc-700 dark:text-zinc-300">{{ __('Data langsung dari sistem') }}</div>
                <div>{{ __('Per') }} {{ now()->translatedFormat('d M Y, H:i') }}</div>
                @if ($progresTeknik)
                    {{-- Progres & LOT dari Excel Admin Teknik sejak 10 Des 2026. --}}
                    <div class="mt-1 text-zinc-400">
                        {{ __('Progres & LOT dari Teknik per') }}
                        {{ $progresTeknik->tanggal_progres->translatedFormat('d M Y') }}
                    </div>
                @elseif ($unggahanMatrix)
                    <div class="mt-1 text-zinc-400">
                        {{ __('Progres, LOT & subcon dari unggahan Matrix') }}
                        {{ $unggahanMatrix->created_at->translatedFormat('d M Y') }}
                    </div>
                @endif
                </div>
            </div>
        </div>

        {{-- ===== TAB ===== --}}
        <div class="mb-5 inline-flex rounded-full border border-zinc-200 bg-white p-1 dark:border-zinc-700 dark:bg-zinc-900">
            @foreach (['mikro' => __('Mikro'), 'makro' => __('Makro'), 'non-lot' => __('Non Lot'), 'akad' => __('Akad')] as $kode => $label)
                <button type="button" wire:click="pilihTab('{{ $kode }}')"
                        @class([
                            'whitespace-nowrap rounded-full px-4 py-2 text-xs font-semibold transition-colors sm:px-6',
                            'bg-violet-700 text-white shadow-sm' => $tab === $kode,
                            'text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white' => $tab !== $kode,
                        ])>
                    {{ $label }}
                </button>
            @endforeach
        </div>

        @if (! $proyekId)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                {{ __('Pilih proyek dulu di picker "Proyek Aktif" pada sidebar kiri.') }}
            </div>
        @else
            {{-- ===== KARTU TAHAP (klik untuk menyaring) ===== --}}
            @php
                $warnaKartu = [
                    'SUDAH AKAD' => 'text-violet-600 dark:text-violet-400',
                    'TERBIT SP3K' => 'text-emerald-700 dark:text-emerald-400',
                    'BERKAS BELUM LENGKAP' => 'text-amber-600 dark:text-amber-400',
                    'BL BELUM WAWANCARA' => 'text-amber-600 dark:text-amber-400',
                    'PROSES BANK' => 'text-blue-600 dark:text-blue-400',
                    'STOK' => 'text-zinc-700 dark:text-zinc-300',
                    'CASH' => 'text-emerald-700 dark:text-emerald-400',
                ];
                // Semua status selalu tampil supaya kartunya tidak berganti-ganti antartab;
                // saat mencari, unit dari tab mana pun bisa muncul, jadi semua status ditampilkan.
                $tahapTampil = collect(MatrixSistemService::URUTAN_TAHAP)
                    ->filter(fn ($s) => $this->mencariSemuaTab() || ($tab === 'akad' ? $s === 'SUDAH AKAD' : $s !== 'SUDAH AKAD'))
                    ->values();
            @endphp

            {{-- Tujuh kartu (Jumlah + enam status) satu baris di layar lebar; tab Akad cukup dua. --}}
            <div @class([
                'mb-4 grid grid-cols-2 gap-2.5',
                'sm:grid-cols-4' => $this->mencariSemuaTab(),
                'sm:grid-cols-4 xl:grid-cols-7' => ! $this->mencariSemuaTab() && $tab !== 'akad',
                'sm:grid-cols-[repeat(auto-fit,minmax(9.5rem,1fr))]' => ! $this->mencariSemuaTab() && $tab === 'akad',
            ])>
                <button type="button" wire:click="$set('seksi', '')"
                        @class([
                            'rounded-2xl border bg-white p-4 text-left transition-all dark:bg-zinc-900',
                            'border-violet-500 ring-2 ring-violet-500/30' => $seksi === '',
                            'border-zinc-200 hover:border-violet-300 dark:border-zinc-700' => $seksi !== '',
                        ])>
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-zinc-500">{{ __('Jumlah') }}</span>
                        @if ($seksi === '')
                            <flux:icon.check-circle class="size-4 text-violet-600" />
                        @endif
                    </div>
                    <div class="mt-1 font-mono text-3xl font-bold tabular-nums text-zinc-900 dark:text-white">
                        {{ number_format($totalSemua, 0, ',', '.') }}
                    </div>
                    <div class="mt-0.5 text-[10px] text-zinc-500">
                        {{ $seksi === '' ? __('semua status') : __('klik untuk semua') }}
                    </div>
                </button>

                @foreach ($tahapTampil as $namaTahap)
                    @php $aktif = $seksi === $namaTahap; @endphp
                    <button type="button" wire:click="pakaiSeksi('{{ $namaTahap }}')"
                            @class([
                                'rounded-2xl border bg-white p-3.5 text-left transition-all dark:bg-zinc-900',
                                'border-violet-500 ring-2 ring-violet-500/30' => $aktif,
                                'border-zinc-200 hover:border-violet-300 dark:border-zinc-700' => ! $aktif,
                            ])>
                        <div class="flex items-start justify-between gap-1.5">
                            <span class="text-[10px] font-bold uppercase leading-tight tracking-wider text-zinc-500">{{ $namaTahap }}</span>
                            @if ($aktif)
                                <flux:icon.check-circle class="size-4 shrink-0 text-violet-600" />
                            @endif
                        </div>
                        <div class="mt-1 font-mono text-2xl font-bold tabular-nums {{ $warnaKartu[$namaTahap] ?? 'text-zinc-700' }}">
                            {{ number_format($jumlahTahap[$namaTahap] ?? 0, 0, ',', '.') }}
                        </div>
                    </button>
                @endforeach
            </div>

            {{-- ===== FILTER ===== --}}
            {{-- Utama: Status dan rentang progres. Sisanya di "Filter lainnya" supaya tidak ramai.
                 Filter yang sedang dipakai tampil sebagai label "Aktif" yang bisa dihapus satu-satu. --}}
            @php
                $jumlahLain = $this->jumlahFilterLain();
                $aktif = $this->filterAktif();
            @endphp
            <div x-data="{ lainnya: @js($jumlahLain > 0) }"
                 class="mb-4 flex flex-col gap-3 rounded-2xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <div class="flex-1">
                        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass"
                                    :placeholder="__('Cari nama konsumen atau unit, mis. CD-20…')" />
                    </div>
                    <div class="flex items-center gap-2">
                        <flux:button icon="adjustments-horizontal" x-on:click="lainnya = ! lainnya">
                            {{ __('Filter lainnya') }}
                            @if ($jumlahLain > 0)
                                <flux:badge size="sm" color="cyan">{{ $jumlahLain }}</flux:badge>
                            @endif
                        </flux:button>
                        @if ($this->adaFilter())
                            <flux:button variant="subtle" icon="x-mark" wire:click="bersihkan">{{ __('Bersihkan') }}</flux:button>
                        @endif
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <div class="col-span-2 sm:col-span-1">
                        <flux:select wire:model.live="seksi" :label="__('Status')">
                            <flux:select.option value="">{{ __('Semua status') }}</flux:select.option>
                            @foreach ($tahapTampil as $s)
                                <flux:select.option :value="$s">{{ $s }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>

                    @if ($this->pakaiFilterPersen())
                        <flux:input type="number" min="0" max="100" wire:model.live.debounce.500ms="progMin"
                                    :label="__('Prog min %')" placeholder="0" />
                        <flux:input type="number" min="0" max="100" wire:model.live.debounce.500ms="progMax"
                                    :label="__('Prog maks %')" placeholder="100" />
                    @endif
                </div>

                @if ($this->pakaiFilterPersen())
                    <p class="text-[11px] text-zinc-500">
                        {{ __('Bawaan') }} <b>{{ __('Mikro') }} 80–100%</b> ·
                        <b>{{ __('Makro') }} {{ __('di bawah 80%') }}</b>. {{ __('Kosongkan = semua unit.') }}
                    </p>
                @endif

                <div x-show="lainnya" x-cloak class="grid grid-cols-2 gap-3 border-t border-zinc-100 pt-3 sm:grid-cols-3 lg:grid-cols-4 dark:border-zinc-800">
                    <flux:select wire:model.live="sales" :label="__('Sales')">
                        <flux:select.option value="">{{ __('Semua') }}</flux:select.option>
                        @foreach ($daftarSales as $s)
                            <flux:select.option :value="$s">{{ $s }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="sumber" :label="__('Sumber Lead')">
                        <flux:select.option value="">{{ __('Semua') }}</flux:select.option>
                        @foreach ($daftarSumber as $s)
                            <flux:select.option :value="$s">{{ $s }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="promo" :label="__('Promo')">
                        <flux:select.option value="">{{ __('Semua') }}</flux:select.option>
                        <flux:select.option value="-">{{ __('Tanpa promo') }}</flux:select.option>
                        @foreach ($daftarPromo as $p)
                            <flux:select.option :value="$p">{{ $p }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="blok" :label="__('Blok')">
                        <flux:select.option value="">{{ __('Semua') }}</flux:select.option>
                        @foreach ($daftarBlok as $b)
                            <flux:select.option :value="$b">{{ $b }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="tipe" :label="__('Tipe')">
                        <flux:select.option value="">{{ __('Semua') }}</flux:select.option>
                        @foreach ($daftarTipe as $t)
                            <flux:select.option :value="$t">{{ $t }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    <flux:select wire:model.live="caraBayar" :label="__('Cara Bayar')">
                        <flux:select.option value="">{{ __('Semua') }}</flux:select.option>
                        <flux:select.option value="KPR">KPR</flux:select.option>
                        <flux:select.option value="CASH">CASH</flux:select.option>
                    </flux:select>

                    <flux:select wire:model.live="bank" :label="__('Bank')">
                        <flux:select.option value="">{{ __('Semua') }}</flux:select.option>
                        @foreach ($daftarBank as $b)
                            <flux:select.option :value="$b">{{ $b }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($aktif !== [])
                    <div class="flex flex-wrap items-center gap-1.5">
                        <span class="text-xs text-zinc-500">{{ __('Aktif:') }}</span>
                        @foreach ($aktif as $f)
                            <flux:badge size="sm" wire:key="aktif-{{ $f['nama'] }}">
                                {{ $f['label'] }}
                                <flux:badge.close wire:click="hapusFilter('{{ $f['nama'] }}')" />
                            </flux:badge>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- ===== DETAIL UNIT ===== --}}
            <div class="mb-3 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="text-base font-bold text-zinc-900 dark:text-white">{{ __('Detail Unit') }}</h2>
                <p class="text-xs text-zinc-500">
                    {{ number_format($unit->count(), 0, ',', '.') }} {{ __('unit ditampilkan') }}
                    @if ($unit->count() !== $totalSemua)
                        {{ __('dari') }} {{ number_format($totalSemua, 0, ',', '.') }}
                    @endif
                    @if ($this->mencariSemuaTab())
                        · {{ __('pencarian mencakup semua tab (Mikro, Makro, Non Lot, Akad)') }}
                    @endif
                </p>
                <p class="text-xs text-zinc-500">
                    {{ __('% Byr dan Sisa dihitung dari UM + biaya tambahan: (UM masuk + BT masuk) ÷ (UM + biaya tambahan). Sisa merah = lebih bayar.') }}
                </p>
            </div>

                {{-- Dua tampilan untuk data yang sama: tabel laporan, atau lembar seperti berkas Excel. --}}
                <div class="inline-flex rounded-lg border border-zinc-200 bg-white p-0.5 dark:border-zinc-700 dark:bg-zinc-900" role="group" aria-label="{{ __('Tampilan') }}">
                    @foreach (['tabel' => [__('Tabel'), 'table-cells'], 'tahap' => [__('Per Tahap'), 'queue-list'], 'excel' => [__('Excel'), 'document-text']] as $kode => [$label, $ikon])
                        <button type="button" wire:click="pilihTampilan('{{ $kode }}')" aria-pressed="{{ $tampilan === $kode ? 'true' : 'false' }}"
                                @class([
                                    'inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition-colors',
                                    'bg-violet-700 text-white shadow-sm' => $tampilan === $kode,
                                    'text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white' => $tampilan !== $kode,
                                ])>
                            <flux:icon :name="$ikon" class="size-4" />
                            {{ $label }}
                        </button>
                    @endforeach
                </div>
            </div>

            @if ($tampilan === 'excel' && $lembar)
                <x-matrix-excel :lembar="$lembar" :sheet="$namaSheet" />
            @elseif ($tampilan === 'tahap' && $lembar)
                <x-matrix-tahap :lembar="$lembar" />
            @else
                <x-matrix-tabel :unit="$unit" :non-lot="$tab === 'non-lot'" :sort-by="$sortBy" :sort-dir="$sortDir" />
            @endif
        @endif
    </div>
</section>
