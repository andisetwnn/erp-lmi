<?php

use App\Models\Master\Proyek;
use App\Support\ProyekAktif;
use Flux\Flux;
use Illuminate\Support\Uri;
use Livewire\Component;

new class extends Component {
    /** 'atas' = bilah atas desktop (sebelah lonceng), 'hp' = bilah atas HP (sebelah tombol menu). */
    public string $tempat = 'atas';

    public ?int $activeProyekId = null;

    public function mount(): void
    {
        $this->activeProyekId = ProyekAktif::id();
    }

    public function with(): array
    {
        return [
            'proyekList' => Proyek::orderBy('nama_proyek')->get(['id', 'nama_proyek', 'nama_perumahan', 'kota_kabupaten']),
            'activeProyek' => $this->activeProyekId ? Proyek::find($this->activeProyekId) : null,
        ];
    }

    public function openPicker(): void
    {
        Flux::modal('global-proyek-picker-'.$this->tempat)->show();
    }

    /**
     * Ganti proyek aktif lalu muat ulang halaman yang sedang dibuka.
     *
     * Muat ulang penuh, bukan sekadar event: badge sidebar, ringkasan, dan
     * komponen yang tidak mendengarkan event tetap menampilkan proyek lama
     * sampai halamannya dibuka ulang. Parameter ?proyek= dibuang dari URL —
     * link yang membawanya sengaja mengganti picker (lihat ProyekAktif), jadi
     * kalau dibiarkan, proyek lama di URL akan menimpa pilihan yang baru.
     */
    public function selectProyek(int $id): void
    {
        if (! Proyek::whereKey($id)->exists()) {
            return;
        }

        session([ProyekAktif::SESI => $id]);
        ProyekAktif::ingat($id);
        $this->activeProyekId = $id;

        $this->redirect($this->halamanSaatIni(), navigate: false);
    }

    private function halamanSaatIni(): string
    {
        $asal = url()->previous();

        // Hanya halaman aplikasi ini sendiri; selain itu kembali ke dashboard.
        if (parse_url($asal, PHP_URL_HOST) !== parse_url(url('/'), PHP_URL_HOST)) {
            return route('dashboard');
        }

        return (string) Uri::of($asal)->withoutQuery(['proyek']);
    }
}; ?>

@php
    // Proyek hanya satu: cukup label, tidak ada yang perlu dipilih.
    $bisaGanti = ! $activeProyek || $proyekList->count() > 1;
    // Logo proyek (berisi namanya) menggantikan ikon + nama; tanpa logo kembali ke ikon + nama.
    $logoProyek = $activeProyek?->logo && \Illuminate\Support\Facades\Storage::disk('public')->exists($activeProyek->logo)
        ? asset('storage/'.$activeProyek->logo)
        : null;
    $judul = $activeProyek ? trim($activeProyek->nama_proyek.' — '.$activeProyek->nama_perumahan.($activeProyek->kota_kabupaten ? ' · '.$activeProyek->kota_kabupaten : '')) : null;
    $kelasChip = $tempat === 'hp'
        ? 'flex h-9 min-w-0 max-w-[52vw] items-center gap-1.5 rounded-full border border-zinc-200 bg-white px-3 text-sm dark:border-zinc-700 dark:bg-zinc-900'
        : 'flex h-10 max-w-72 items-center gap-2 rounded-full border border-zinc-200 bg-white px-3.5 text-sm shadow-sm dark:border-zinc-700 dark:bg-zinc-900';
@endphp

<div class="min-w-0">
    @if ($bisaGanti)
        <button type="button" wire:click="openPicker" title="{{ $judul ?? __('Pilih proyek') }}"
                class="{{ $kelasChip }} transition hover:border-zinc-400 hover:bg-zinc-50 dark:hover:border-zinc-500 dark:hover:bg-zinc-800">
            @if ($logoProyek)
                <img src="{{ $logoProyek }}" alt="{{ $activeProyek->nama_proyek }}" class="{{ $tempat === 'hp' ? 'h-5 max-w-36' : 'h-6 max-w-44' }} w-auto object-contain" />
            @else
                <flux:icon.home-modern variant="mini" class="shrink-0 text-zinc-500" />
                <span @class(['truncate font-semibold', 'text-zinc-800 dark:text-zinc-100' => $activeProyek, 'text-amber-700 dark:text-amber-400' => ! $activeProyek])>
                    {{ $activeProyek?->nama_proyek ?? __('Pilih Proyek') }}
                </span>
            @endif
            <flux:icon.chevron-down variant="micro" class="shrink-0 text-zinc-400" />
        </button>
    @else
        <div class="{{ $kelasChip }}" title="{{ $judul }}">
            @if ($logoProyek)
                <img src="{{ $logoProyek }}" alt="{{ $activeProyek->nama_proyek }}" class="{{ $tempat === 'hp' ? 'h-5 max-w-36' : 'h-6 max-w-44' }} w-auto object-contain" />
            @else
                <flux:icon.home-modern variant="mini" class="shrink-0 text-zinc-500" />
                <span class="truncate font-semibold text-zinc-800 dark:text-zinc-100">{{ $activeProyek->nama_proyek }}</span>
            @endif
        </div>
    @endif

    <flux:modal :name="'global-proyek-picker-'.$tempat" class="md:w-lg">
        <div class="space-y-5">
            <flux:heading size="lg">{{ __('Pilih Proyek Aktif') }}</flux:heading>

            @if ($proyekList->isEmpty())
                <div class="py-8 text-center">
                    <flux:icon.home-modern class="mx-auto size-12 text-zinc-400" />
                    <flux:heading class="mt-3">{{ __('Belum ada proyek') }}</flux:heading>
                    <flux:subheading>{{ __('Buat proyek dulu.') }}</flux:subheading>
                    <flux:button :href="route('master.proyek.index')" wire:navigate
                                 variant="primary" icon="plus" class="mt-4">
                        {{ __('Buat Proyek') }}
                    </flux:button>
                </div>
            @else
                <div class="-mx-2 max-h-96 space-y-1 overflow-y-auto px-2">
                    @foreach ($proyekList as $p)
                        <button type="button" wire:click="selectProyek({{ $p->id }})"
                                @class([
                                    'flex w-full items-center justify-between rounded-lg border px-4 py-3 text-start transition',
                                    'border-zinc-200 hover:border-zinc-400 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:border-zinc-500 dark:hover:bg-zinc-800' => $activeProyekId != $p->id,
                                    'border-blue-500 bg-blue-50 dark:border-blue-400 dark:bg-blue-950/30' => $activeProyekId == $p->id,
                                ])>
                            <div class="min-w-0 flex-1">
                                <div class="truncate font-medium text-zinc-900 dark:text-white">{{ $p->nama_proyek }}</div>
                                <div class="truncate text-xs text-zinc-500">
                                    {{ $p->nama_perumahan }}@if ($p->kota_kabupaten) <span class="text-zinc-400">· {{ $p->kota_kabupaten }}</span>@endif
                                </div>
                            </div>
                            @if ($activeProyekId == $p->id)
                                <flux:icon.check-circle class="ms-3 size-5 shrink-0 text-blue-600 dark:text-blue-400" />
                            @else
                                <flux:icon.chevron-right class="ms-3 size-4 shrink-0 text-zinc-400" />
                            @endif
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    </flux:modal>
</div>
