<?php

use App\Models\Master\Perusahaan;
use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Proyek;
use App\Services\ProgresTeknikService;
use App\Support\ProyekAktif;
use Barryvdh\DomPDF\Facade\Pdf;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Rekap Progress Mingguan per SPK (14 Des 2026) — sama dengan PDF REKAP yang dibuat
 * Admin Teknik tiap minggu, tapi angkanya dari unggahan: minggu ini = rata-rata
 * progres unit, minggu lalu = unggahan sebelumnya, rencana & keterangan dari REKAP.
 */
new #[Title('Rekap Progress Mingguan')] class extends Component
{
    #[Url(as: 'proyek')]
    public ?int $proyekId = null;

    /** Satu minggu = satu unggahan. Kosong = yang terakhir. */
    #[Url(as: 'minggu')]
    public ?int $unggahanId = null;

    public function mount(): void
    {
        $this->proyekId = ProyekAktif::sinkron($this->proyekId);
    }

    #[On('active-proyek-changed')]
    public function syncProyek(int $proyekId): void
    {
        $this->proyekId = $proyekId;
        $this->unggahanId = null;
    }

    private function unggahan(): ?ProgresTeknikUnggahan
    {
        if (! $this->proyekId) {
            return null;
        }

        $q = ProgresTeknikUnggahan::where('proyek_id', $this->proyekId);

        return ($this->unggahanId ? (clone $q)->find($this->unggahanId) : null) ?? $q->latest('id')->first();
    }

    public function unduhPdf()
    {
        $unggahan = $this->unggahan();

        if (! $unggahan) {
            return null;
        }

        $data = ProgresTeknikService::rekapMingguan($unggahan) + [
            'proyek' => Proyek::find($this->proyekId),
            'perusahaan' => Perusahaan::first(),
        ];
        $pdf = Pdf::loadView('exports.rekap-progres-mingguan-pdf', $data)->setPaper('a4', 'landscape');

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            'Rekap Progress Mingguan '.$unggahan->tanggal_progres->format('Y-m-d').'.pdf',
        );
    }

    public function with(): array
    {
        $unggahan = $this->unggahan();

        return [
            'proyek' => $this->proyekId ? Proyek::find($this->proyekId) : null,
            'pilihan' => $this->proyekId
                // Unggahan ulang di minggu yang sama: yang terakhir saja yang dipilih.
                ? ProgresTeknikUnggahan::where('proyek_id', $this->proyekId)->latest('id')->get(['id', 'tanggal_progres', 'created_at'])
                    ->unique(fn ($p) => $p->tanggal_progres->toDateString())->sortByDesc('tanggal_progres')->values()
                : collect(),
            'rekap' => $unggahan ? ProgresTeknikService::rekapMingguan($unggahan) : null,
        ];
    }
}; ?>

@php
    $persen = fn ($v) => $v === null ? '—' : \App\Models\Master\Rumah::teksPersen($v).'%';
    $selisih = fn ($v) => $v === null ? '—' : ($v > 0 ? '+' : ($v < 0 ? '−' : '')).\App\Models\Master\Rumah::teksPersen(abs($v)).'%';
    $warnaDeviasi = fn ($v) => match (true) {
        $v === null => 'text-zinc-400',
        $v <= -5 => 'font-bold text-rose-600 dark:text-rose-400',
        $v < 0 => 'text-amber-600 dark:text-amber-400',
        default => 'text-emerald-700 dark:text-emerald-400',
    };
@endphp

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-cyan-500 to-cyan-700 text-white shadow-sm">
                    <flux:icon.chart-bar class="size-6" />
                </div>
                <div class="min-w-0">
                    <flux:heading size="xl">{{ __('Rekap Progress Mingguan') }}</flux:heading>
                    <flux:subheading>{{ __('Progres pembangunan rumah per SPK, dari unggahan Excel Teknik') }}</flux:subheading>
                </div>
            </div>
            @if ($rekap)
                <div class="flex flex-wrap items-end gap-2">
                    <div class="w-full sm:w-64">
                        <flux:select wire:model.live="unggahanId" size="sm" :label="__('Minggu')">
                            @foreach ($pilihan as $p)
                                <flux:select.option :value="$p->id">{{ __('Per') }} {{ $p->tanggal_progres->translatedFormat('d F Y') }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <flux:button size="sm" icon="arrow-down-tray" wire:click="unduhPdf">{{ __('Unduh PDF') }}</flux:button>
                </div>
            @endif
        </div>

        @if (! $proyek)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                {{ __('Pilih proyek dulu di tombol "Pilih Proyek" pada menu samping.') }}
            </div>
        @elseif (! $rekap)
            <div class="rounded-2xl border border-zinc-200 bg-white px-5 py-10 text-center text-sm text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900">
                {{ __('Belum ada unggahan progres. Rekap muncul setelah Excel progres Teknik diunggah.') }}
            </div>
        @else
            @php $r = $rekap['ringkasan']; @endphp

            <div class="mb-4 grid grid-cols-2 gap-px overflow-hidden rounded-2xl border border-zinc-200 bg-zinc-200 md:grid-cols-4 dark:border-zinc-700 dark:bg-zinc-700">
                @foreach ([
                    [__('Rumah dalam SPK'), number_format($r['rumah'], 0, ',', '.').' unit'],
                    [__('Jumlah SPK'), $r['spk'].' SPK'],
                    [__('Rata-rata kenaikan'), $persen($r['rata_kenaikan'])],
                    [__('Pembangunan rata-rata / minggu'), $r['per_minggu'] === null ? '—' : \App\Models\Master\Rumah::teksPersen($r['per_minggu']).' unit'],
                ] as [$label, $angka])
                    <div class="bg-white px-5 py-3 dark:bg-zinc-900">
                        <div class="font-mono text-xl font-bold tabular-nums text-zinc-900 dark:text-white">{{ $angka }}</div>
                        <div class="text-xs text-zinc-600 dark:text-zinc-400">{{ $label }}</div>
                    </div>
                @endforeach
            </div>

            <p class="mb-3 text-xs text-zinc-500">
                {{ __('Progres per') }} <b class="text-zinc-700 dark:text-zinc-300">{{ $rekap['unggahan']->tanggal_progres->translatedFormat('d F Y') }}</b>.
                {{ __('Minggu lalu:') }}
                {{ $rekap['sebelumnya'] ? __('unggahan per :t', ['t' => $rekap['sebelumnya']->tanggal_progres->translatedFormat('d F Y')]) : __('dari kolom REKAP di berkas yang sama (unggahan pertama)') }}.
                {{ __('Deviasi = progres minggu ini dikurangi rencana; merah bila tertinggal 5% atau lebih.') }}
            </p>

            {{-- HP: satu kartu per SPK --}}
            <div class="divide-y divide-zinc-100 overflow-hidden rounded-2xl border border-zinc-200 bg-white sm:hidden dark:divide-zinc-800 dark:border-zinc-700 dark:bg-zinc-900">
                @foreach ($rekap['baris'] as $b)
                    <div wire:key="hp-{{ $b['spk_id'] }}" class="px-4 py-3">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-semibold text-zinc-900 dark:text-white">Lot {{ $b['lot'] }} · {{ $b['subcon'] }}</div>
                                <div class="font-mono text-[11px] text-zinc-500">{{ $b['nomor'] }} · {{ $b['vol'] }} unit</div>
                            </div>
                            <flux:badge size="sm" :color="$b['keterangan'] === 'Selesai' ? 'emerald' : 'zinc'">{{ $b['keterangan'] }}</flux:badge>
                        </div>
                        <div class="mt-2 grid grid-cols-3 gap-2 text-xs">
                            <div><div class="text-zinc-500">{{ __('Minggu ini') }}</div><div class="font-mono font-bold tabular-nums">{{ $persen($b['progres']) }}</div></div>
                            <div><div class="text-zinc-500">{{ __('Kenaikan') }}</div><div class="font-mono tabular-nums">{{ $selisih($b['kenaikan']) }}</div></div>
                            <div><div class="text-zinc-500">{{ __('Deviasi') }}</div><div class="font-mono tabular-nums {{ $warnaDeviasi($b['deviasi']) }}">{{ $selisih($b['deviasi']) }}</div></div>
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="hidden overflow-hidden rounded-2xl border border-zinc-200 bg-white sm:grid dark:border-zinc-700 dark:bg-zinc-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-[10px] uppercase tracking-wider text-zinc-500 dark:bg-zinc-800">
                            <tr>
                                <th class="px-3 py-2.5 text-right font-bold">No</th>
                                <th class="px-3 py-2.5 text-left font-bold">{{ __('Sub-cont') }}</th>
                                <th class="px-3 py-2.5 text-left font-bold">{{ __('Lot') }}</th>
                                <th class="px-3 py-2.5 text-left font-bold">SPK</th>
                                <th class="px-3 py-2.5 text-right font-bold">{{ __('Vol') }}</th>
                                <th class="px-3 py-2.5 text-left font-bold">{{ __('Type Blok') }}</th>
                                <th class="px-3 py-2.5 text-right font-bold">{{ __('Minggu lalu') }}</th>
                                <th class="px-3 py-2.5 text-right font-bold">{{ __('Minggu ini') }}</th>
                                <th class="px-3 py-2.5 text-right font-bold">{{ __('Kenaikan') }}</th>
                                <th class="px-3 py-2.5 text-right font-bold">{{ __('Rencana') }}</th>
                                <th class="px-3 py-2.5 text-right font-bold">{{ __('Deviasi') }}</th>
                                <th class="px-3 py-2.5 text-left font-bold">{{ __('Ket') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($rekap['baris'] as $i => $b)
                                <tr wire:key="spk-{{ $b['spk_id'] }}">
                                    <td class="px-3 py-2 text-right text-zinc-400">{{ $i + 1 }}</td>
                                    <td class="whitespace-nowrap px-3 py-2">{{ $b['subcon'] }}</td>
                                    <td class="px-3 py-2 font-semibold">{{ $b['lot'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 font-mono text-xs">
                                        <a href="{{ route('teknik.spk.show', $b['spk_id']) }}" wire:navigate class="hover:underline">{{ $b['nomor'] }}</a>
                                    </td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ $b['vol'] }}</td>
                                    <td class="max-w-xs px-3 py-2 text-xs text-zinc-600 dark:text-zinc-400">{{ $b['teks'] }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums text-zinc-500">{{ $persen($b['progres_lalu']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono font-bold tabular-nums">{{ $persen($b['progres']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ $selisih($b['kenaikan']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums text-zinc-500">{{ $persen($b['rencana']) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ $warnaDeviasi($b['deviasi']) }}">{{ $selisih($b['deviasi']) }}</td>
                                    <td class="px-3 py-2">
                                        <flux:badge size="sm" :color="$b['keterangan'] === 'Selesai' ? 'emerald' : 'zinc'">{{ $b['keterangan'] }}</flux:badge>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
</section>
