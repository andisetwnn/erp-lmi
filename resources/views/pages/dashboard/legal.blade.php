<?php

use App\Models\Master\BankKpr;
use App\Models\Master\Rumah;
use App\Models\Master\Sertifikat;
use App\Services\SertifikatService;
use App\Support\ProyekAktif;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Dashboard Admin Legal — posisi dokumen legal unit, dari PBG sampai balik nama.
 *
 * Kartu tahapnya dihitung dengan rumus yang sama dengan kartu Data Sertifikat
 * (SertifikatService::TAHAP_UNIT), dan tiap kartu membuka halaman itu dengan
 * saringan yang sama. Tidak menampilkan harga maupun pembayaran: role ini hanya
 * mengurus dokumen.
 */
new #[Title('Dashboard')] class extends Component
{
    /** Banyaknya unit di tiap daftar "perlu ditindaklanjuti". */
    private const BATAS_DAFTAR = 8;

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

        $layanan = app(SertifikatService::class);
        $unit = Rumah::query()->where('rumah.proyek_id', $this->filterProyek);
        $legal = Sertifikat::query()->whereHas('rumah', fn ($q) => $q->where('proyek_id', $this->filterProyek));

        // Kelengkapan tiap dokumen: berapa unit yang isiannya sudah ada.
        $kelengkapan = [
            'PBG' => (clone $legal)->whereNotNull('pbg_nomor')->count(),
            'Sertifikat' => (clone $legal)->where(fn ($x) => $x->whereNotNull('nomor_sertifikat')->orWhereNotNull('nib'))->count(),
            'NOP PBB' => (clone $legal)->whereNotNull('nop_pbb')->count(),
            'PPJB' => (clone $legal)->whereNotNull('ppjb_nomor')->count(),
            'AJB' => (clone $legal)->where(fn ($x) => $x->whereNotNull('ajb_tanggal')->orWhereNotNull('ajb_nomor'))->count(),
            'Balik nama' => (clone $legal)->whereNotNull('balik_nama_tanggal')->count(),
        ];

        // Yang paling lama menunggu tampil paling atas.
        $akadBelumSertifikat = $layanan->saringTahap(clone $unit, 'akad_belum_sertifikat')
            ->with(['sprAktif.prospectCustomer:id,nama_lengkap', 'sprAktif.pemberkasan:id,spr_id,bank_kode'])
            ->get(['rumah.id', 'rumah.blok', 'rumah.nomor_unit'])
            ->sortBy(fn (Rumah $r) => $r->sprAktif?->tgl_akad?->timestamp ?? PHP_INT_MAX)
            ->take(self::BATAS_DAFTAR)
            ->values();

        $ajbBelumBalikNama = $layanan->saringTahap(clone $unit, 'ajb_belum_balik_nama')
            ->with(['sertifikat:id,rumah_id,ajb_tanggal,ajb_nomor,ppat', 'sprAktif.prospectCustomer:id,nama_lengkap'])
            ->get(['rumah.id', 'rumah.blok', 'rumah.nomor_unit'])
            ->sortBy(fn (Rumah $r) => $r->sertifikat?->ajb_tanggal?->timestamp ?? PHP_INT_MAX)
            ->take(self::BATAS_DAFTAR)
            ->values();

        return [
            'perluProyek' => false,
            'total' => (clone $unit)->count(),
            'labelTahap' => SertifikatService::TAHAP_UNIT,
            'tahap' => $layanan->hitungTahap($unit),
            'kelengkapan' => $kelengkapan,
            'akadBelumSertifikat' => $akadBelumSertifikat,
            'ajbBelumBalikNama' => $ajbBelumBalikNama,
            'namaBank' => BankKpr::terindeks()->map(fn (BankKpr $b) => $b->nama),
        ];
    }
}; ?>

@php
    $warnaAngka = [
        'zinc' => 'text-zinc-800 dark:text-zinc-200',
        'emerald' => 'text-emerald-700 dark:text-emerald-400',
        'rose' => 'text-rose-700 dark:text-rose-400',
        'amber' => 'text-amber-700 dark:text-amber-400',
    ];
    $hariLalu = fn ($tanggal) => $tanggal ? max(0, (int) floor($tanggal->startOfDay()->diffInDays(now()->startOfDay()))) : null;
@endphp

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">

        {{-- HEADER --}}
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <flux:heading size="xl">{{ __('Dashboard') }}</flux:heading>
                <flux:subheading>{{ __('Sertifikat & dokumen legal unit') }}</flux:subheading>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <x-dashboard-switcher current="legal" />
                @canany(['legal.lihat', 'legal.sertifikat.kelola'])
                    <flux:button size="sm" variant="primary" icon="clipboard-document-check" :href="route('perizinan.sertifikat.index')" wire:navigate>
                        {{ __('Data Sertifikat') }}
                    </flux:button>
                @endcanany
            </div>
        </div>

        {{-- Data dashboard milik satu proyek, sama seperti dashboard role lain. --}}
        @if ($perluProyek)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                {{ __('Pilih proyek dulu di picker "Proyek Aktif" pada sidebar kiri untuk menampilkan dashboard.') }}
            </div>
        @else
            {{-- POSISI UNIT — kartu yang sama dengan Data Sertifikat; klik untuk membuka daftarnya --}}
            <div class="mb-6 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
                @foreach ($labelTahap as $kode => [$judul, $keterangan, $warna])
                    @php $jumlah = $tahap[$kode] ?? 0; @endphp
                    <a href="{{ route('perizinan.sertifikat.index', ['tahap' => $kode]) }}" wire:navigate
                       class="flex flex-col rounded-xl border border-zinc-200 bg-white p-4 shadow-sm transition hover:border-zinc-400 dark:border-zinc-700 dark:bg-zinc-900 dark:hover:border-zinc-500">
                        <span class="text-xs font-semibold text-zinc-800 dark:text-zinc-200">{{ $judul }}</span>
                        <span class="text-[11px] text-zinc-500">{{ $keterangan }}</span>
                        <span @class([
                            'mt-auto pt-3 font-mono text-2xl font-bold tabular-nums',
                            $warnaAngka[$warna] => $jumlah > 0,
                            'text-zinc-300 dark:text-zinc-600' => $jumlah === 0,
                        ])>{{ number_format($jumlah, 0, ',', '.') }}</span>
                    </a>
                @endforeach
            </div>

            {{-- KELENGKAPAN DOKUMEN --}}
            <div class="mb-6 rounded-xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="mb-3 flex items-center gap-2">
                    <flux:icon.document-check class="size-5 text-zinc-500" />
                    <h2 class="text-base font-bold">{{ __('Kelengkapan Dokumen') }}</h2>
                    <span class="ml-auto whitespace-nowrap text-[10px] font-semibold uppercase tracking-wide text-zinc-500">
                        {{ __('dari') }} {{ number_format($total, 0, ',', '.') }} {{ __('unit') }}
                    </span>
                </div>
                <div class="grid gap-x-8 gap-y-4 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($kelengkapan as $dokumen => $ada)
                        @php $persen = $total > 0 ? round($ada / $total * 100) : 0; @endphp
                        <div>
                            <div class="flex items-baseline justify-between text-sm">
                                <span class="font-semibold">{{ $dokumen }}</span>
                                <span class="font-mono text-xs tabular-nums text-zinc-500">
                                    <span class="font-bold text-zinc-800 dark:text-zinc-200">{{ number_format($ada, 0, ',', '.') }}</span>
                                    · {{ $persen }}%
                                </span>
                            </div>
                            <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div class="h-full rounded-full bg-emerald-500" style="width: {{ $persen }}%"></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="grid items-start gap-4 lg:grid-cols-2">
                {{-- SUDAH AKAD, SERTIFIKAT BELUM TERBIT --}}
                <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="mb-3 flex items-center gap-2">
                        <flux:icon.exclamation-triangle class="size-5 text-rose-600" />
                        <h2 class="text-base font-bold">{{ __('Sudah Akad, Sertifikat Belum Terbit') }}</h2>
                    </div>
                    @if ($akadBelumSertifikat->isEmpty())
                        <div class="py-8 text-center text-sm text-zinc-500">{{ __('Semua unit yang sudah akad sudah punya sertifikat.') }}</div>
                    @else
                        <div class="space-y-2">
                            @foreach ($akadBelumSertifikat as $r)
                                @php
                                    $akad = $r->sprAktif?->tgl_akad;
                                    $bank = $namaBank[$r->sprAktif?->pemberkasan?->bank_kode] ?? null;
                                @endphp
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-100 px-3 py-2 dark:border-zinc-800">
                                    <div class="min-w-0">
                                        <div class="text-sm font-semibold">{{ $r->kode_unit }}</div>
                                        <div class="truncate text-[11px] text-zinc-500">
                                            {{ $r->sprAktif?->prospectCustomer?->nama_lengkap ?? '—' }}@if ($bank) · {{ $bank }}@endif
                                        </div>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        <div class="font-mono text-xs tabular-nums">{{ $akad?->translatedFormat('d M Y') ?? '—' }}</div>
                                        @if ($akad)
                                            <div class="text-[10px] font-semibold text-rose-700 dark:text-rose-400">{{ $hariLalu($akad) }} {{ __('hari sejak akad') }}</div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        @if (($tahap['akad_belum_sertifikat'] ?? 0) > $akadBelumSertifikat->count())
                            <a href="{{ route('perizinan.sertifikat.index', ['tahap' => 'akad_belum_sertifikat']) }}" wire:navigate
                               class="mt-3 inline-block text-xs font-semibold text-zinc-600 hover:underline dark:text-zinc-300">
                                {{ __('Lihat semua') }} ({{ number_format($tahap['akad_belum_sertifikat'], 0, ',', '.') }}) →
                            </a>
                        @endif
                    @endif
                </div>

                {{-- SUDAH AJB, BELUM BALIK NAMA --}}
                <div class="rounded-xl border border-zinc-200 bg-white p-4 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="mb-3 flex items-center gap-2">
                        <flux:icon.clock class="size-5 text-amber-600" />
                        <h2 class="text-base font-bold">{{ __('Sudah AJB, Belum Balik Nama') }}</h2>
                    </div>
                    @if ($ajbBelumBalikNama->isEmpty())
                        <div class="py-8 text-center text-sm text-zinc-500">{{ __('Tidak ada unit yang menunggu balik nama.') }}</div>
                    @else
                        <div class="space-y-2">
                            @foreach ($ajbBelumBalikNama as $r)
                                @php $ajb = $r->sertifikat?->ajb_tanggal; @endphp
                                <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-100 px-3 py-2 dark:border-zinc-800">
                                    <div class="min-w-0">
                                        <div class="text-sm font-semibold">{{ $r->kode_unit }}</div>
                                        <div class="truncate text-[11px] text-zinc-500">
                                            {{ $r->sprAktif?->prospectCustomer?->nama_lengkap ?? '—' }}@if ($r->sertifikat?->ppat) · {{ $r->sertifikat->ppat }}@endif
                                        </div>
                                    </div>
                                    <div class="shrink-0 text-right">
                                        <div class="font-mono text-xs tabular-nums">{{ $ajb?->translatedFormat('d M Y') ?? '—' }}</div>
                                        @if ($ajb)
                                            <div class="text-[10px] font-semibold text-amber-700 dark:text-amber-400">{{ $hariLalu($ajb) }} {{ __('hari sejak AJB') }}</div>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        @if (($tahap['ajb_belum_balik_nama'] ?? 0) > $ajbBelumBalikNama->count())
                            <a href="{{ route('perizinan.sertifikat.index', ['tahap' => 'ajb_belum_balik_nama']) }}" wire:navigate
                               class="mt-3 inline-block text-xs font-semibold text-zinc-600 hover:underline dark:text-zinc-300">
                                {{ __('Lihat semua') }} ({{ number_format($tahap['ajb_belum_balik_nama'], 0, ',', '.') }}) →
                            </a>
                        @endif
                    @endif
                </div>
            </div>
        @endif
    </div>
</section>
