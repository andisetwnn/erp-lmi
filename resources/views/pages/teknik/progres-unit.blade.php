<?php

use App\Exports\ProgresSemuaUnitExport;
use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Services\ProgresTeknikService;
use App\Support\ProyekAktif;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Progres Semua Unit (14 Des 2026) — pengganti berkas "PROGRES SEMUA UNIT" yang dulu
 * disusun Admin Teknik: setiap unit dalam SPK di REKAP unggahan terakhir, urut LOT.
 * Hanya melihat; angkanya berubah lewat Unggah Progres.
 */
new #[Title('Progres Semua Unit')] class extends Component
{
    #[Url(as: 'proyek')]
    public ?int $proyekId = null;

    #[Url(as: 'cari')]
    public string $cari = '';

    #[Url(as: 'lot')]
    public string $lot = '';

    #[Url(as: 'belum')]
    public bool $belumSelesai = false;

    public function mount(): void
    {
        $this->proyekId = ProyekAktif::sinkron($this->proyekId);
    }

    #[On('active-proyek-changed')]
    public function syncProyek(int $proyekId): void
    {
        $this->proyekId = $proyekId;
        $this->lot = '';
    }

    private function unggahan(): ?ProgresTeknikUnggahan
    {
        return $this->proyekId ? ProgresTeknikUnggahan::terakhir($this->proyekId) : null;
    }

    public function unduhExcel(): mixed
    {
        abort_unless(auth()->user()?->can('teknik.spk.lihat'), 403);

        $unggahan = $this->unggahan();
        if (! $unggahan) {
            return null;
        }

        $export = new ProgresSemuaUnitExport(Proyek::findOrFail($this->proyekId), $unggahan);
        $buku = $export->spreadsheet();

        return response()->streamDownload(
            fn () => (new Xlsx($buku))->save('php://output'),
            $export->namaBerkas(),
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function with(): array
    {
        $unggahan = $this->unggahan();
        // SPK yang sudah selesai (ARSIP REKAP) ikut tampil di bawah SPK berjalan (21 Des 2026).
        $semua = collect($unggahan ? ProgresTeknikService::progresSemuaUnit($unggahan, true) : []);
        $unitSemua = $semua->flatMap(fn ($l) => $l['unit']);
        $unitBerjalan = $semua->where('selesai', false)->flatMap(fn ($l) => $l['unit']);

        // Kode unit dicari persis (CD-20 / CD20 / cd 20); kata lain mencari subcon atau nomor SPK.
        $kata = trim($this->cari);
        $kode = $kata === '' ? null : Rumah::uraiKodeUnit($kata);
        $tampil = $semua
            ->when($this->lot !== '', fn ($c) => $c->where('lot', $this->lot))
            ->map(function ($l) use ($kata, $kode) {
                $cocokKelompok = $kata === '' || (! $kode && (str_contains(mb_strtolower((string) $l['subcon']), mb_strtolower($kata))
                    || str_contains(mb_strtolower($l['nomor']), mb_strtolower($kata))));
                $l['unit'] = collect($l['unit'])
                    ->when($kode, fn ($u) => $u->filter(fn ($x) => Rumah::uraiKodeUnit($x['kode']) === $kode))
                    ->when(! $kode && ! $cocokKelompok, fn ($u) => $u->take(0))
                    ->when($this->belumSelesai, fn ($u) => $u->filter(fn ($x) => $x['progres'] < 100))
                    ->values()->all();

                return $l;
            })
            ->filter(fn ($l) => $l['unit'] !== [])
            ->values();

        return [
            'proyek' => $this->proyekId ? Proyek::find($this->proyekId) : null,
            'unggahan' => $unggahan,
            'semuaLot' => $semua->pluck('lot')->unique()->sort(SORT_NATURAL)->values(),
            'berjalan' => $tampil->where('selesai', false)->values(),
            'kelompokSelesai' => $tampil->where('selesai', true)->values(),
            'ringkasan' => [
                'unit' => $unitSemua->count(),
                'selesai' => $unitSemua->where('progres', '>=', 100)->count(),
                'dibangun' => $unitSemua->filter(fn ($u) => $u['progres'] > 0 && $u['progres'] < 100)->count(),
                // Rata-rata dari SPK berjalan saja — unit yang sudah 100% tidak ikut mendongkraknya.
                'rata' => $unitBerjalan->isEmpty() ? null : round((float) $unitBerjalan->avg('progres'), 2),
            ],
            'jumlahTampil' => $tampil->sum(fn ($l) => count($l['unit'])),
        ];
    }
}; ?>

@php
    $persen = fn ($v) => $v === null ? '—' : \App\Models\Master\Rumah::teksPersen($v).'%';
    $warnaBatang = fn ($v) => match (true) {
        $v >= 100 => 'bg-emerald-500',
        $v >= 80 => 'bg-cyan-500',
        $v > 0 => 'bg-amber-500',
        default => 'bg-zinc-300 dark:bg-zinc-600',
    };
@endphp

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-cyan-500 to-cyan-700 text-white shadow-sm">
                    <flux:icon.squares-2x2 class="size-6" />
                </div>
                <div class="min-w-0">
                    <flux:heading size="xl">{{ __('Progres Semua Unit') }}</flux:heading>
                    <flux:subheading>{{ __('Setiap unit dalam SPK, urut LOT, dari unggahan Excel Teknik — yang masih berjalan di atas, yang sudah selesai di bawah') }}</flux:subheading>
                </div>
            </div>
            @if ($unggahan)
                <div class="flex flex-wrap items-center gap-2">
                    <flux:button size="sm" icon="arrow-down-tray" wire:click="unduhExcel">{{ __('Unduh Excel') }}</flux:button>
                </div>
            @endif
        </div>

        @if (! $proyek)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                {{ __('Pilih proyek dulu di tombol "Pilih Proyek" pada menu samping.') }}
            </div>
        @elseif (! $unggahan)
            <div class="rounded-2xl border border-zinc-200 bg-white px-5 py-10 text-center text-sm text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900">
                {{ __('Belum ada unggahan progres. Daftar ini muncul setelah Excel progres Teknik diunggah.') }}
            </div>
        @else
            <div class="mb-4 grid grid-cols-2 gap-px overflow-hidden rounded-2xl border border-zinc-200 bg-zinc-200 md:grid-cols-4 dark:border-zinc-700 dark:bg-zinc-700">
                @foreach ([
                    [__('Unit dalam SPK'), number_format($ringkasan['unit'], 0, ',', '.').' unit'],
                    [__('Sedang dibangun'), $ringkasan['dibangun'].' unit'],
                    [__('Selesai (100%)'), $ringkasan['selesai'].' unit'],
                    [__('Rata-rata SPK berjalan'), $persen($ringkasan['rata'])],
                ] as [$label, $angka])
                    <div class="bg-white px-5 py-3 dark:bg-zinc-900">
                        <div class="font-mono text-xl font-bold tabular-nums text-zinc-900 dark:text-white">{{ $angka }}</div>
                        <div class="text-xs text-zinc-600 dark:text-zinc-400">{{ $label }}</div>
                    </div>
                @endforeach
            </div>

            <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-center">
                <div class="sm:w-72">
                    <flux:input wire:model.live.debounce.300ms="cari" icon="magnifying-glass" size="sm" :placeholder="__('Cari unit, subcon, atau SPK…')" />
                </div>
                <div class="sm:w-40">
                    <flux:select wire:model.live="lot" size="sm">
                        <flux:select.option value="">{{ __('Semua LOT') }}</flux:select.option>
                        @foreach ($semuaLot as $l)
                            <flux:select.option :value="$l">LOT {{ $l }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>
                <flux:checkbox wire:model.live="belumSelesai" :label="__('Belum selesai saja')" />
            </div>

            <p class="mb-3 text-xs text-zinc-500">
                {{ __('Progres per') }} <b class="text-zinc-700 dark:text-zinc-300">{{ $unggahan->tanggal_progres->translatedFormat('d F Y') }}</b>
                · {{ __(':n unit tampil', ['n' => $jumlahTampil]) }}.
                {{ __('Angka tiap unit = total unit itu di sheet subkon; angka di judul LOT = rata-ratanya.') }}
            </p>

            @if ($berjalan->isEmpty() && $kelompokSelesai->isEmpty())
                <div class="rounded-2xl border border-zinc-200 bg-white px-5 py-10 text-center text-sm text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900">
                    {{ __('Tidak ada unit yang cocok. Ubah kata kunci atau pilihan LOT.') }}
                </div>
            @else
                @foreach ([[null, $berjalan], [__('SPK selesai'), $kelompokSelesai]] as [$judulBagian, $daftar])
                    @continue($daftar->isEmpty())
                    @if ($judulBagian)
                        <div class="mb-3 mt-6 flex items-baseline gap-2">
                            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">{{ $judulBagian }}</h2>
                            <span class="text-xs text-zinc-500">{{ $daftar->count() }} SPK · {{ $daftar->sum(fn ($l) => count($l['unit'])) }} unit</span>
                        </div>
                    @endif
                    <div class="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                        @foreach ($daftar as $l)
                            <div wire:key="lot-{{ $l['spk_id'] }}-{{ $l['lot'] }}" class="overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                                <div class="flex items-start justify-between gap-3 px-4 pt-3">
                                    <div class="min-w-0">
                                        <div class="font-semibold text-zinc-900 dark:text-white">LOT {{ $l['lot'] }} · {{ $l['subcon'] }}</div>
                                        <div class="truncate font-mono text-[11px] text-zinc-500">
                                            <a href="{{ route('teknik.spk.show', $l['spk_id']) }}" wire:navigate class="hover:underline">{{ $l['nomor'] }}</a>
                                            · {{ count($l['unit']) }} unit
                                        </div>
                                    </div>
                                    <div class="shrink-0 font-mono text-lg font-bold tabular-nums text-zinc-900 dark:text-white">{{ $persen($l['rata']) }}</div>
                                </div>
                                <div class="mx-4 mt-2 h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                    <div class="h-full rounded-full {{ $warnaBatang($l['rata']) }}" style="width: {{ min(100, max(0, $l['rata'])) }}%"></div>
                                </div>
                                <div class="grid grid-cols-3 gap-1.5 p-3 sm:grid-cols-4">
                                    @foreach ($l['unit'] as $u)
                                        <div wire:key="unit-{{ $u['rumah_id'] }}" class="rounded-lg border border-zinc-100 px-2 py-1.5 dark:border-zinc-800">
                                            <div class="font-mono text-xs font-bold text-zinc-900 dark:text-white">{{ $u['kode'] }}</div>
                                            <div class="font-mono text-[11px] tabular-nums text-zinc-600 dark:text-zinc-400">{{ $persen($u['progres']) }}</div>
                                            <div class="mt-1 h-1 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                                <div class="h-full rounded-full {{ $warnaBatang($u['progres']) }}" style="width: {{ min(100, max(0, $u['progres'])) }}%"></div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endforeach
            @endif
        @endif
    </div>
</section>
