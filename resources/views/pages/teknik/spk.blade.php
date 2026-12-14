<?php

use App\Models\Master\Rumah;
use App\Models\Teknik\Spk;
use App\Models\Teknik\SpkUnit;
use App\Support\ProyekAktif;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/** Daftar SPK pembangunan per proyek aktif. Penyetuju langsung dibukakan antreannya. */
new #[Title('SPK')] class extends Component {
    use WithPagination;

    #[Url(as: 'proyek')]
    public ?int $proyekId = null;

    #[Url(as: 'tab')]
    public string $tab = '';

    #[Url(as: 'q')]
    public string $cari = '';

    public const TAB = [
        'diajukan' => 'Menunggu persetujuan',
        'draft' => 'Draft & ditolak',
        'terbit' => 'Terbit',
        'semua' => 'Semua',
    ];

    /** Untuk yang hanya melihat: tanpa antrean persetujuan dan draft yang memang bukan urusannya. */
    public const TAB_LIHAT = [
        'berjalan' => 'Berjalan',
        'selesai' => 'Selesai',
        'semua' => 'Semua',
    ];

    public function mount(): void
    {
        $this->proyekId = ProyekAktif::sinkron($this->proyekId);

        if (! array_key_exists($this->tab, $this->daftarTab())) {
            $this->tab = match (true) {
                Auth::user()?->can('teknik.spk.setujui') => 'diajukan',
                $this->ikutAlur() => 'semua',
                default => 'berjalan',
            };
        }
    }

    #[On('active-proyek-changed')]
    public function syncProyek(int $proyekId): void
    {
        $this->proyekId = $proyekId;
        $this->resetPage();
    }

    public function pilihTab(string $tab): void
    {
        if (array_key_exists($tab, $this->daftarTab())) {
            $this->tab = $tab;
            $this->resetPage();
        }
    }

    public function updatingCari(): void
    {
        $this->resetPage();
    }

    /** Pembuat dan penyetuju SPK melihat alur permintaan; selebihnya hanya SPK yang berjalan. */
    public function ikutAlur(): bool
    {
        return (bool) Auth::user()?->canAny(['teknik.spk.kelola', 'teknik.spk.setujui']);
    }

    /** @return array<string, string> */
    public function daftarTab(): array
    {
        return $this->ikutAlur() ? self::TAB : self::TAB_LIHAT;
    }

    private function dasar(): Builder
    {
        return Spk::query()
            ->where('proyek_id', $this->proyekId ?? 0)
            ->when(trim($this->cari) !== '', function ($q) {
                $kata = '%'.trim($this->cari).'%';
                $q->where(fn ($qq) => $qq->where('nomor', 'like', $kata)->orWhere('judul', 'like', $kata)
                    ->orWhereHas('subcon', fn ($s) => $s->where('nama', 'like', $kata)));
            });
    }

    private function saringTab(Builder $q, string $tab): Builder
    {
        return match ($tab) {
            'diajukan' => $q->where('status', 'diajukan'),
            'draft' => $q->whereIn('status', ['draft', 'ditolak']),
            'terbit' => $q->whereIn('status', ['terbit', 'selesai', 'ditutup']),
            'berjalan' => $q->where('status', 'terbit'),
            'selesai' => $q->whereIn('status', ['selesai', 'ditutup']),
            default => $q,
        };
    }

    public function with(): array
    {
        $daftar = $this->saringTab($this->dasar(), $this->tab)
            ->with('subcon:id,nama')->withCount('units')
            // Rata-rata progres unitnya menurut Data Rumah.
            ->addSelect(['progres_rata' => SpkUnit::query()
                ->join('rumah', 'rumah.id', '=', 'spk_unit.rumah_id')
                ->whereColumn('spk_unit.spk_id', 'spk.id')
                ->selectRaw('AVG(rumah.progres_fisik)')])
            ->orderByRaw("CASE status WHEN 'diajukan' THEN 0 WHEN 'ditolak' THEN 1 WHEN 'draft' THEN 2 WHEN 'terbit' THEN 3 ELSE 4 END")
            // Mengikuti nomor SPK = urutan lot; permintaan yang belum bernomor di atas.
            ->orderBy('nomor')
            ->latest('id');

        return [
            'daftar' => $this->proyekId ? $daftar->paginate(25) : null,
            'jumlah' => collect($this->daftarTab())->map(fn ($l, $k) => $this->saringTab($this->dasar(), $k)->count())->all(),
        ];
    }
}; ?>

<section class="w-full">
    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-start gap-3 sm:items-center">
                <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-orange-500 to-amber-600 text-white shadow-sm">
                    <flux:icon.clipboard-document-list class="size-6" />
                </div>
                <div>
                    <flux:heading size="xl">SPK Pembangunan</flux:heading>
                    <flux:subheading>SPK pembangunan rumah beserta subcon dan unitnya.</flux:subheading>
                </div>
            </div>
            @can('teknik.spk.kelola')
                <flux:button variant="primary" icon="plus" :href="route('teknik.spk.create')" wire:navigate>Buat permintaan SPK</flux:button>
            @endcan
        </div>

        @if (! $proyekId)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                Pilih proyek dulu di picker "Proyek Aktif" pada sidebar kiri.
            </div>
        @else
            <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div class="flex w-full gap-1 overflow-x-auto rounded-full border border-zinc-200 bg-white p-1 sm:w-auto dark:border-zinc-700 dark:bg-zinc-900">
                    @foreach ($this->daftarTab() as $kode => $label)
                        <button type="button" wire:click="pilihTab('{{ $kode }}')"
                                @class([
                                    'shrink-0 whitespace-nowrap rounded-full px-3 py-1.5 text-xs font-semibold transition-colors',
                                    'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' => $tab === $kode,
                                    'text-zinc-600 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-white' => $tab !== $kode,
                                ])>
                            {{ $label }}
                            <span @class(['ml-1 font-mono tabular-nums', 'opacity-70' => $tab === $kode, 'text-zinc-400' => $tab !== $kode, 'text-amber-600' => $kode === 'diajukan' && $tab !== $kode && $jumlah[$kode] > 0])>{{ $jumlah[$kode] }}</span>
                        </button>
                    @endforeach
                </div>
                <div class="sm:w-72">
                    <flux:input wire:model.live.debounce.300ms="cari" icon="magnifying-glass" placeholder="Cari nomor, judul, subcon…" size="sm" />
                </div>
            </div>

            {{-- HP: satu kartu per SPK; tabel mulai layar sm. --}}
            <div class="divide-y divide-zinc-100 overflow-hidden rounded-lg border border-zinc-200 bg-white sm:hidden dark:divide-zinc-800 dark:border-zinc-700 dark:bg-zinc-900">
                @forelse ($daftar as $s)
                    <a href="{{ route('teknik.spk.show', $s->id) }}" wire:navigate wire:key="spk-hp-{{ $s->id }}" class="block px-4 py-3">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-mono text-xs font-semibold">{{ $s->label() }}</div>
                                <div class="text-sm text-zinc-600 dark:text-zinc-400">{{ $s->judul }}</div>
                            </div>
                            <flux:badge size="sm" :color="$s->warnaStatus()">{{ $s->labelStatus() }}</flux:badge>
                        </div>
                        <div class="mt-1 text-xs text-zinc-500">
                            {{ $s->subcon?->nama ?? '—' }} · {{ $s->units_count }} unit
                            @if ($s->progres_rata !== null) · progres {{ Rumah::teksPersen($s->progres_rata) }}% @endif
                        </div>
                    </a>
                @empty
                    <div class="px-4 py-12 text-center text-sm text-zinc-500">
                        {{ $tab === 'diajukan' ? 'Tidak ada SPK yang menunggu persetujuan.' : 'Belum ada SPK.' }}
                    </div>
                @endforelse
            </div>

            <div class="hidden overflow-hidden rounded-lg border border-zinc-200 bg-white sm:grid dark:border-zinc-700 dark:bg-zinc-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left text-[10px] font-semibold uppercase text-zinc-500 dark:bg-zinc-800">
                            <tr>
                                <th class="px-4 py-2.5">SPK</th>
                                <th class="px-4 py-2.5">Subcon</th>
                                <th class="px-4 py-2.5 text-right">Unit</th>
                                <th class="px-4 py-2.5 text-right">Progres</th>
                                <th class="px-4 py-2.5 text-right">Nilai kontrak</th>
                                <th class="px-4 py-2.5">Jadwal</th>
                                <th class="px-4 py-2.5">Status</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($daftar as $s)
                                <tr wire:key="spk-{{ $s->id }}" class="cursor-pointer hover:bg-zinc-50 dark:hover:bg-zinc-800/50"
                                    onclick="Livewire.navigate('{{ route('teknik.spk.show', $s->id) }}')">
                                    <td class="px-4 py-3">
                                        <div class="font-mono text-xs font-semibold">{{ $s->label() }}</div>
                                        <div class="text-zinc-600 dark:text-zinc-400">{{ $s->judul }}</div>
                                    </td>
                                    <td class="px-4 py-3">{{ $s->subcon?->nama ?? '—' }}</td>
                                    <td class="px-4 py-3 text-right tabular-nums">{{ $s->units_count }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">{{ $s->progres_rata === null ? '—' : Rumah::teksPersen($s->progres_rata).'%' }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right font-mono tabular-nums">{{ (float) $s->nilai_kontrak > 0 ? number_format((float) $s->nilai_kontrak, 0, ',', '.') : '—' }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-xs text-zinc-600 dark:text-zinc-400">
                                        @if ($s->tanggal_mulai)
                                            {{ $s->tanggal_mulai->format('d/m/y') }} – {{ $s->target_selesai?->format('d/m/y') ?? '—' }}
                                            @if ($s->durasi_minggu) <span class="text-zinc-400">· {{ $s->durasi_minggu }} mgg</span> @endif
                                        @else
                                            {{ $s->tanggal_spk?->format('d/m/y') ?? '—' }}
                                        @endif
                                    </td>
                                    <td class="px-4 py-3"><flux:badge size="sm" :color="$s->warnaStatus()">{{ $s->labelStatus() }}</flux:badge></td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-4 py-12 text-center text-sm text-zinc-500">
                                        {{ $tab === 'diajukan' ? 'Tidak ada SPK yang menunggu persetujuan.' : 'Belum ada SPK.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="mt-3">{{ $daftar->links() }}</div>
        @endif
    </div>
</section>
