<?php

use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Rumah;
use App\Services\ProgresTeknikService;
use App\Support\ProyekAktif;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Dashboard Admin Teknik — progres pembangunan dari unggahan Excel mingguan Teknik
 * (sejak 14 Des 2026): status unggahan, angka utama, SPK berjalan, riwayat unggahan.
 *
 * Tidak menampilkan harga, uang muka, maupun data keuangan apa pun.
 */
new #[Title('Dashboard')] class extends Component
{
    /** Lewat dari ini sejak tanggal progres terakhir, dashboard mengingatkan untuk mengunggah. */
    public const BATAS_HARI_UNGGAH = 7;

    public ?int $filterProyek = null;

    public function mount(): void
    {
        $this->filterProyek = ProyekAktif::sinkron($this->filterProyek);
    }

    #[On('active-proyek-changed')]
    public function syncFromGlobalPicker(int $proyekId): void
    {
        $this->filterProyek = $proyekId;
    }

    public function with(): array
    {
        // Tanpa proyek terpilih tidak ada yang dihitung — lihat gerbang di template.
        if (! $this->filterProyek) {
            return ['perluProyek' => true];
        }

        $unit = fn () => Rumah::where('proyek_id', $this->filterProyek);
        $terakhir = ProgresTeknikUnggahan::with('uploadedBy:id,name')->where('proyek_id', $this->filterProyek)->latest('id')->first();
        $rekap = $terakhir ? ProgresTeknikService::rekapMingguan($terakhir) : null;

        return [
            'total' => $unit()->count(),
            'belumMulai' => $unit()->where(fn ($q) => $q->whereNull('progres_fisik')->orWhere('progres_fisik', 0))->count(),
            'proses' => $unit()->where('progres_fisik', '>', 0)->where('progres_fisik', '<', 100)->count(),
            'hampirSelesai' => $unit()->where('progres_fisik', '>=', 80)->where('progres_fisik', '<', 100)->count(),
            'selesai' => $unit()->where('progres_fisik', 100)->count(),
            'terakhir' => $terakhir,
            'hariSejak' => $terakhir ? (int) abs($terakhir->tanggal_progres->startOfDay()->diffInDays(today())) : null,
            'rekap' => $rekap,
            // Yang paling tertinggal dari rencana tampil paling atas.
            'spkBerjalan' => collect($rekap['baris'] ?? [])
                ->filter(fn ($b) => ($b['progres'] ?? 0) < 100)
                ->sortBy(fn ($b) => $b['deviasi'] ?? 0)
                ->values(),
            'riwayat' => ProgresTeknikUnggahan::with('uploadedBy:id,name')->where('proyek_id', $this->filterProyek)->latest('id')->take(5)->get(),
        ];
    }
}; ?>

@php
    $persen = fn ($v) => $v === null ? '—' : Rumah::teksPersen($v).'%';
    $selisih = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : ($v < 0 ? '−' : '')).Rumah::teksPersen(abs($v)).'%';
@endphp

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">

        {{-- HEADER --}}
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <flux:heading size="xl">{{ __('Dashboard') }}</flux:heading>
                <flux:subheading>{{ __('Progres pembangunan rumah dari Excel mingguan Teknik') }}</flux:subheading>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <x-dashboard-switcher current="teknik" />
                <x-tombol-panduan modul="teknik" />
                @can('teknik.spk.lihat')
                    <flux:button size="sm" icon="chart-bar" :href="route('teknik.rekap-mingguan')" wire:navigate>{{ __('Rekap Mingguan') }}</flux:button>
                @endcan
                @can('teknik.rumah.update')
                    <flux:button size="sm" variant="primary" icon="arrow-up-tray" :href="route('teknik.unggah-progres')" wire:navigate>{{ __('Unggah Progres') }}</flux:button>
                @endcan
            </div>
        </div>

        {{-- Data dashboard milik satu proyek. Tanpa proyek terpilih yang tampil
             ajakan memilih, bukan angka gabungan semua proyek. --}}
        @if ($perluProyek ?? false)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                {{ __('Pilih proyek dulu di picker "Proyek Aktif" pada sidebar kiri untuk menampilkan dashboard.') }}
            </div>
        @else

        {{-- STATUS UNGGAHAN --}}
        @if (! $terakhir)
            <div class="mb-4 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                <flux:icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
                <p>{{ __('Belum ada unggahan progres. Unggah Excel progres mingguan Teknik untuk mulai.') }}</p>
            </div>
        @elseif ($hariSejak > $this::BATAS_HARI_UNGGAH)
            <div class="mb-4 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                <flux:icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
                <p>
                    {{ __('Progres terakhir per') }} <b>{{ $terakhir->tanggal_progres->translatedFormat('d F Y') }}</b>
                    ({{ __(':n hari lalu', ['n' => $hariSejak]) }}). {{ __('Saatnya unggah progres minggu ini.') }}
                </p>
            </div>
        @else
            <div class="mb-4 flex items-start gap-3 rounded-xl border border-cyan-200 bg-cyan-50 px-4 py-3 text-sm text-cyan-900 dark:border-cyan-900 dark:bg-cyan-950/40 dark:text-cyan-200">
                <flux:icon.check-circle class="mt-0.5 size-5 shrink-0" />
                <p>
                    {{ __('Progres per') }} <b>{{ $terakhir->tanggal_progres->translatedFormat('d F Y') }}</b> ·
                    {{ __(':n unit diperbarui', ['n' => $terakhir->jumlah_diperbarui]) }} ·
                    {{ __('diunggah') }} {{ $terakhir->created_at->translatedFormat('d M Y, H:i') }}
                    @if ($terakhir->uploadedBy) {{ __('oleh') }} {{ $terakhir->uploadedBy->name }} @endif
                </p>
            </div>
        @endif

        {{-- KARTU UTAMA --}}
        <div class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
            <div class="rounded-xl border border-orange-200 bg-linear-to-br from-orange-50 to-white p-4 shadow-sm dark:border-orange-900/40 dark:from-orange-950/30 dark:to-zinc-900">
                <div class="text-[10px] font-bold uppercase tracking-wide text-orange-700 dark:text-orange-400">{{ __('Sedang Dibangun') }}</div>
                <div class="mt-1 font-mono text-2xl font-bold tabular-nums text-orange-900 dark:text-orange-100">{{ number_format($proses) }}</div>
                <div class="mt-2 text-[10px] text-zinc-500">{{ __('Total :t unit · Belum Dicatat :b', ['t' => number_format($total), 'b' => number_format($belumMulai)]) }}</div>
            </div>
            <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="text-[10px] font-bold uppercase tracking-wide text-zinc-500">{{ __('Progres 80–99%') }}</div>
                <div class="mt-1 font-mono text-2xl font-bold tabular-nums">{{ number_format($hampirSelesai) }}</div>
                <div class="mt-2 text-[10px] text-zinc-500">{{ __('Mendekati selesai') }}</div>
            </div>
            <div class="rounded-xl border border-emerald-200 bg-linear-to-br from-emerald-50 to-white p-4 shadow-sm dark:border-emerald-900/40 dark:from-emerald-950/30 dark:to-zinc-900">
                <div class="text-[10px] font-bold uppercase tracking-wide text-emerald-700 dark:text-emerald-400">{{ __('Selesai') }}</div>
                <div class="mt-1 font-mono text-2xl font-bold tabular-nums text-emerald-900 dark:text-emerald-100">{{ number_format($selesai) }}</div>
                <div class="mt-2 text-[10px] text-zinc-500">{{ __('Progres 100 persen') }}</div>
            </div>
            <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="text-[10px] font-bold uppercase tracking-wide text-zinc-500">{{ __('Kenaikan Minggu Ini') }}</div>
                <div class="mt-1 font-mono text-2xl font-bold tabular-nums">{{ $persen($rekap['ringkasan']['rata_kenaikan'] ?? null) }}</div>
                <div class="mt-2 text-[10px] text-zinc-500">
                    @if (($rekap['ringkasan']['per_minggu'] ?? null) !== null)
                        {{ __('± :n unit selesai per minggu', ['n' => Rumah::teksPersen($rekap['ringkasan']['per_minggu'])]) }}
                    @else
                        {{ __('Rata-rata per SPK') }}
                    @endif
                </div>
            </div>
        </div>

        <div class="grid gap-4 lg:grid-cols-3">
            {{-- SPK BERJALAN --}}
            <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-sm lg:col-span-2 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="mb-3 flex flex-wrap items-center gap-2">
                    <flux:icon.clipboard-document-list class="size-5 text-cyan-600" />
                    <h2 class="text-base font-bold">{{ __('SPK Berjalan') }}</h2>
                    <span class="text-[10px] font-semibold uppercase tracking-wide text-zinc-500">{{ __('paling tertinggal dari rencana di atas') }}</span>
                    @can('teknik.spk.lihat')
                        <a href="{{ route('teknik.rekap-mingguan') }}" wire:navigate class="ml-auto text-xs font-semibold text-cyan-700 hover:underline dark:text-cyan-400">{{ __('Rekap lengkap') }} →</a>
                    @endcan
                </div>
                @if ($spkBerjalan->isEmpty())
                    <div class="py-8 text-center text-sm text-zinc-500">{{ $terakhir ? __('Semua SPK di rekap terakhir sudah selesai.') : __('SPK muncul setelah ada unggahan progres.') }}</div>
                @else
                    <div class="space-y-2">
                        @foreach ($spkBerjalan as $b)
                            <div wire:key="spk-{{ $b['spk_id'] }}" class="rounded-lg border border-zinc-100 px-3 py-2 dark:border-zinc-800">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                    <span class="text-sm font-semibold">Lot {{ $b['lot'] }} · {{ $b['subcon'] }} <span class="font-normal text-zinc-500">· {{ $b['vol'] }} unit</span></span>
                                    <span class="font-mono text-xs tabular-nums">
                                        <b>{{ $persen($b['progres']) }}</b>
                                        <span class="text-zinc-500">({{ $selisih($b['kenaikan']) }})</span>
                                        @if ($b['deviasi'] !== null)
                                            <span @class([
                                                'ml-1 rounded px-1.5 py-0.5 text-[10px] font-semibold',
                                                'bg-rose-50 text-rose-700 dark:bg-rose-950/40 dark:text-rose-400' => $b['deviasi'] <= -5,
                                                'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-400' => $b['deviasi'] > -5 && $b['deviasi'] < 0,
                                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-400' => $b['deviasi'] >= 0,
                                            ])>{{ __('deviasi') }} {{ $selisih($b['deviasi']) }}</span>
                                        @endif
                                    </span>
                                </div>
                                <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                    <div @class([
                                        'h-full rounded-full',
                                        'bg-rose-500' => ($b['deviasi'] ?? 0) <= -5,
                                        'bg-amber-500' => ($b['deviasi'] ?? 0) > -5 && ($b['deviasi'] ?? 0) < 0,
                                        'bg-emerald-500' => ($b['deviasi'] ?? 0) >= 0,
                                    ]) style="width: {{ max(2, min(100, (float) $b['progres'])) }}%"></div>
                                </div>
                                <div class="mt-1 text-[10px] text-zinc-500">
                                    {{ $b['nomor'] }}
                                    @if ($b['rencana'] !== null) · {{ __('rencana') }} {{ $persen($b['rencana']) }} @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- RIWAYAT UNGGAHAN --}}
            <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="mb-3 flex items-center gap-2">
                    <flux:icon.clock class="size-5 text-zinc-500" />
                    <h2 class="text-base font-bold">{{ __('Riwayat Unggahan') }}</h2>
                </div>
                @if ($riwayat->isEmpty())
                    <div class="py-8 text-center text-sm text-zinc-500">{{ __('Belum ada unggahan progres.') }}</div>
                @else
                    <div class="space-y-2">
                        @foreach ($riwayat as $u)
                            <div wire:key="unggah-{{ $u->id }}" class="rounded-lg border border-zinc-100 px-3 py-2 dark:border-zinc-800">
                                <div class="flex items-center justify-between text-sm">
                                    <span class="font-semibold">{{ __('Per') }} {{ $u->tanggal_progres->translatedFormat('d M Y') }}</span>
                                    <span class="font-mono text-xs tabular-nums text-zinc-600 dark:text-zinc-400">{{ __(':n unit', ['n' => $u->jumlah_diperbarui]) }}</span>
                                </div>
                                <div class="mt-0.5 truncate text-[10px] text-zinc-500" title="{{ $u->nama_berkas }}">
                                    {{ $u->created_at->diffForHumans() }}
                                    @if ($u->uploadedBy) · {{ $u->uploadedBy->name }} @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        @endif
    </div>
</section>
