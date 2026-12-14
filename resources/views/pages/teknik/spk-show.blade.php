<?php

use App\Models\Master\Rumah;
use App\Models\Teknik\Spk;
use App\Models\Teknik\SpkUnit;
use App\Services\SpkService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Detail SPK: persetujuan (alur DDM), unit per LOT, dan sesudah terbit — jadwal kurva-S. */
new #[Title('Detail SPK')] class extends Component {
    public int $spkId;

    public string $alasanTolak = '';

    public function mount(int $id): void
    {
        $this->spkId = Spk::findOrFail($id)->id;
    }

    private function spk(): Spk
    {
        return Spk::findOrFail($this->spkId);
    }

    private function jalankan(callable $aksi, string $pesan): void
    {
        try {
            $aksi(app(SpkService::class));
        } catch (ValidationException $e) {
            Flux::toast(variant: 'danger', text: implode(' ', collect($e->errors())->flatten()->all()));

            return;
        }

        Flux::toast(variant: 'success', text: $pesan);
    }

    public function ajukan(): void
    {
        abort_unless(Auth::user()?->can('teknik.spk.kelola'), 403);
        $this->jalankan(fn (SpkService $s) => $s->ajukan($this->spk(), Auth::id()), 'Permintaan SPK diajukan untuk disetujui.');
    }

    public function setujui(): void
    {
        abort_unless(Auth::user()?->can('teknik.spk.setujui'), 403);
        $this->jalankan(fn (SpkService $s) => $s->setujui($this->spk(), Auth::id()), 'SPK disetujui dan terbit.');
    }

    public function tolak(): void
    {
        abort_unless(Auth::user()?->can('teknik.spk.setujui'), 403);
        $this->validate(['alasanTolak' => ['required', 'string', 'max:500']], [], ['alasanTolak' => 'alasan']);

        $this->jalankan(fn (SpkService $s) => $s->tolak($this->spk(), $this->alasanTolak, Auth::id()), 'Permintaan SPK ditolak.');
        $this->reset('alasanTolak');
        Flux::modal('tolak-spk')->close();
    }

    public function hapus(): void
    {
        abort_unless(Auth::user()?->can('teknik.spk.kelola'), 403);

        try {
            app(SpkService::class)->hapus($this->spk());
        } catch (ValidationException $e) {
            Flux::toast(variant: 'danger', text: implode(' ', collect($e->errors())->flatten()->all()));

            return;
        }

        Flux::toast(variant: 'success', text: 'Draft SPK dihapus.');
        $this->redirectRoute('teknik.spk.index', navigate: true);
    }

    public function with(): array
    {
        $spk = Spk::with(['proyek', 'subcon', 'lots', 'units.rumah', 'units.lot', 'units.tahapan', 'jadwal', 'pembuat:id,name', 'penyetuju:id,name', 'penolak:id,name'])
            ->findOrFail($this->spkId);

        return [
            'spk' => $spk,
            'masalah' => $spk->bisaDiubah() ? app(SpkService::class)->periksa($spk) : [],
            'perLot' => $spk->units->sortBy(fn ($u) => [$u->lot?->urutan ?? 0, $u->rumah?->blok, strlen((string) $u->rumah?->nomor_unit), $u->rumah?->nomor_unit])
                ->groupBy(fn ($u) => $u->lot?->nama ?? 'Tanpa LOT'),
            'contohTahapan' => $spk->units->first()?->tahapan->groupBy('nama_grup') ?? collect(),
            'target' => $spk->targetPada(),
            // Tanpa checklist pengawas, progres unit mengikuti Data Rumah (Excel progres Teknik).
            'progresUnit' => fn (SpkUnit $u) => $u->tahapan->isNotEmpty() ? $u->progres() : (float) ($u->rumah?->progres_fisik ?? 0),
            'dariExcel' => $spk->sumber === Spk::SUMBER_EXCEL,
        ];
    }
}; ?>

<section class="w-full">
    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        {{-- KEPALA --}}
        <div class="mb-6 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex items-start gap-3">
                <a href="{{ route('teknik.spk.index') }}" wire:navigate
                   class="mt-1 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-zinc-200 bg-white text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">
                    <flux:icon.arrow-left class="size-4" />
                </a>
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:heading size="xl" class="font-mono">{{ $spk->label() }}</flux:heading>
                        <flux:badge :color="$spk->warnaStatus()">{{ $spk->labelStatus() }}</flux:badge>
                    </div>
                    <flux:subheading>{{ $spk->judul }} · {{ $spk->proyek?->nama_proyek }}</flux:subheading>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                @if ($spk->bisaDiubah())
                    @can('teknik.spk.kelola')
                        <flux:button size="sm" icon="trash" variant="ghost" wire:click="hapus" wire:confirm="Hapus draft SPK ini?">Hapus</flux:button>
                        <flux:button size="sm" icon="pencil-square" :href="route('teknik.spk.edit', $spk->id)" wire:navigate>Ubah</flux:button>
                        <flux:button size="sm" variant="primary" icon="paper-airplane" wire:click="ajukan" :disabled="$masalah !== []">Ajukan</flux:button>
                    @endcan
                @elseif ($spk->status === 'diajukan')
                    @can('teknik.spk.setujui')
                        <flux:modal.trigger name="tolak-spk"><flux:button size="sm" variant="danger" icon="x-mark">Tolak</flux:button></flux:modal.trigger>
                        <flux:button size="sm" variant="primary" icon="check" wire:click="setujui" wire:confirm="Setujui dan terbitkan SPK ini?">Setujui &amp; terbitkan</flux:button>
                    @endcan
                @endif
            </div>
        </div>

        @if ($spk->status === 'ditolak' && $spk->alasan_tolak)
            <div class="mb-4 rounded-lg border border-rose-200 bg-rose-50 p-4 text-sm text-rose-900 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
                <b>Ditolak</b> oleh {{ $spk->penolak?->name ?? '—' }} {{ $spk->ditolak_at?->format('d/m/Y H:i') }}: {{ $spk->alasan_tolak }}
            </div>
        @endif

        @if ($masalah)
            <div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                <p class="mb-1 font-semibold">Belum bisa diajukan:</p>
                <ul class="list-disc space-y-0.5 pl-5">@foreach ($masalah as $m) <li>{{ $m }}</li> @endforeach</ul>
            </div>
        @endif

        {{-- RINGKASAN --}}
        <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
            @php $rataProgres = $spk->units->isEmpty() ? null : $spk->units->avg($progresUnit); @endphp
            @foreach ([
                ['Subcon', $spk->subcon?->nama ?? '—'],
                ['Nilai kontrak', (float) $spk->nilai_kontrak > 0 ? 'Rp '.number_format((float) $spk->nilai_kontrak, 0, ',', '.') : '—'],
                $spk->tanggal_mulai
                    ? ['Jadwal', $spk->tanggal_mulai->format('d/m/Y').' – '.($spk->target_selesai?->format('d/m/Y') ?? '—')]
                    : ['Tanggal SPK', $spk->tanggal_spk?->format('d/m/Y') ?? '—'],
                $spk->status === 'terbit' && $spk->jadwal->isNotEmpty()
                    ? ['Target s.d. minggu lalu', number_format((float) $target, 2, ',', '.').'%']
                    : ['Progres rata-rata', $rataProgres === null ? '—' : Rumah::teksPersen($rataProgres).'%'],
            ] as [$label, $isi])
                <div class="rounded-lg border border-zinc-200 bg-white p-3 dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="text-[10px] font-bold uppercase text-zinc-500">{{ $label }}</div>
                    <div class="mt-1 text-sm font-semibold">{{ $isi }}</div>
                </div>
            @endforeach
        </div>

        {{-- JEJAK PERSETUJUAN --}}
        <div class="mb-4 flex flex-wrap gap-x-6 gap-y-1 text-xs text-zinc-500">
            @if ($dariExcel)
                <span>Dicatat dari unggahan progres Teknik · {{ $spk->created_at->format('d/m/Y H:i') }}</span>
            @else
                <span>Dibuat {{ $spk->pembuat?->name ?? '—' }} · {{ $spk->created_at->format('d/m/Y H:i') }}</span>
            @endif
            @if ($spk->diajukan_at) <span>Diajukan {{ $spk->diajukan_at->format('d/m/Y H:i') }}</span> @endif
            @if ($spk->disetujui_at) <span>Disetujui {{ $spk->penyetuju?->name ?? '—' }} · {{ $spk->disetujui_at->format('d/m/Y H:i') }}</span> @endif
        </div>

        @if ($spk->status === 'terbit' && $spk->jadwal->isNotEmpty())
            {{-- KURVA-S RENCANA --}}
            @php
                $minggu = $spk->jadwal;
                $n = max(1, $minggu->count());
                $lebar = 600; $tinggi = 180;
                $titik = $minggu->map(fn ($j, $i) => round(($i + 1) / $n * $lebar, 1).','.round($tinggi - (float) $j->rencana_kumulatif / 100 * $tinggi, 1))->prepend('0,'.$tinggi)->implode(' ');
            @endphp
            <div class="mb-4 rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="mb-2 flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                    <div class="text-sm font-semibold">Kurva-S rencana · {{ $n }} minggu</div>
                    <div class="text-xs text-zinc-500">Realisasi muncul setelah pengawas mulai mengisi progres.</div>
                </div>
                <svg viewBox="0 0 {{ $lebar }} {{ $tinggi }}" class="h-44 w-full" preserveAspectRatio="none">
                    @foreach ([25, 50, 75] as $g)
                        <line x1="0" x2="{{ $lebar }}" y1="{{ $tinggi - $g / 100 * $tinggi }}" y2="{{ $tinggi - $g / 100 * $tinggi }}" class="stroke-zinc-200 dark:stroke-zinc-700" stroke-width="1" />
                    @endforeach
                    <polyline points="{{ $titik }}" fill="none" class="stroke-orange-500" stroke-width="2.5" vector-effect="non-scaling-stroke" />
                </svg>
                <div class="mt-3 overflow-x-auto">
                    <table class="w-full text-xs">
                        <tr class="text-zinc-500"><td class="py-1 pr-3 font-semibold">Minggu</td>@foreach ($minggu as $j)<td class="px-1.5 py-1 text-right tabular-nums">{{ $j->minggu_ke }}</td>@endforeach</tr>
                        <tr class="text-zinc-500"><td class="py-1 pr-3 font-semibold">Mulai</td>@foreach ($minggu as $j)<td class="whitespace-nowrap px-1.5 py-1 text-right tabular-nums">{{ $j->tanggal_mulai->format('d/m') }}</td>@endforeach</tr>
                        <tr><td class="py-1 pr-3 font-semibold text-zinc-500">Rencana %</td>@foreach ($minggu as $j)<td class="px-1.5 py-1 text-right font-mono tabular-nums">{{ rtrim(rtrim(number_format((float) $j->rencana_kumulatif, 2, ',', ''), '0'), ',') }}</td>@endforeach</tr>
                    </table>
                </div>
            </div>
        @endif

        <div class="grid gap-4 lg:grid-cols-2">
            {{-- UNIT PER LOT --}}
            <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-100 px-4 py-2.5 text-sm font-semibold dark:border-zinc-800">Unit ({{ $spk->units->count() }})</div>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left text-[10px] font-semibold uppercase text-zinc-500 dark:bg-zinc-800">
                            <tr>
                                <th class="px-4 py-2">Unit</th>
                                <th class="px-4 py-2">Tipe</th>
                                <th class="px-4 py-2 text-right">Borongan</th>
                                @if (in_array($spk->status, ['terbit', 'selesai'], true)) <th class="px-4 py-2 text-right">Progres</th> @endif
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($perLot as $lot => $units)
                                <tr class="bg-zinc-50/70 dark:bg-zinc-800/40"><td colspan="4" class="px-4 py-1.5 text-xs font-bold">{{ $lot }} · {{ $units->count() }} unit</td></tr>
                                @foreach ($units as $u)
                                    <tr wire:key="u-{{ $u->id }}">
                                        <td class="whitespace-nowrap px-4 py-2 font-mono font-semibold">{{ $u->rumah?->kode_unit }}</td>
                                        <td class="px-4 py-2 text-zinc-600 dark:text-zinc-400">{{ $u->tipe_nama ?? '—' }}</td>
                                        <td class="px-4 py-2 text-right font-mono tabular-nums">{{ $u->totalBorongan() > 0 ? number_format($u->totalBorongan(), 0, ',', '.') : '—' }}</td>
                                        @if (in_array($spk->status, ['terbit', 'selesai'], true)) <td class="px-4 py-2 text-right font-mono tabular-nums">{{ Rumah::teksPersen($progresUnit($u)) }}%</td> @endif
                                    </tr>
                                @endforeach
                            @empty
                                <tr><td colspan="4" class="px-4 py-8 text-center text-zinc-500">Belum ada unit.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>

            {{-- BOBOT PEKERJAAN (SALINAN) / KETENTUAN --}}
            <div class="space-y-4">
                @if ($contohTahapan->isNotEmpty())
                    <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                        <div class="border-b border-zinc-100 px-4 py-2.5 text-sm font-semibold dark:border-zinc-800">Bobot pekerjaan yang dipakai SPK ini</div>
                        <div class="max-h-96 overflow-y-auto">
                            <table class="w-full text-xs">
                                @foreach ($contohTahapan as $grup => $items)
                                    <tr class="bg-zinc-50/70 dark:bg-zinc-800/40"><td colspan="3" class="px-4 py-1.5 font-bold uppercase">{{ $items->first()->kode_grup }} {{ $grup }}</td></tr>
                                    @foreach ($items as $t)
                                        <tr class="border-t border-zinc-100 dark:border-zinc-800">
                                            <td class="px-4 py-1.5">{{ $t->nama }}</td>
                                            <td class="px-2 py-1.5 text-right font-mono tabular-nums">{{ rtrim(rtrim(number_format((float) $t->bobot, 4, ',', ''), '0'), ',') }}%</td>
                                            <td class="px-4 py-1.5 text-right text-zinc-500">M{{ $t->minggu_ke }}{{ $t->durasi_minggu > 1 ? '–'.($t->minggu_ke + $t->durasi_minggu - 1) : '' }}</td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            </table>
                        </div>
                    </div>
                @endif

                {{-- Ketentuan bawaan bukan isi SPK asal Excel; jangan dipajang seolah-olah tertulis di sana. --}}
                @unless ($dariExcel)
                @php $k = $spk->ketentuanLengkap(); @endphp
                <div class="rounded-lg border border-zinc-200 bg-white p-4 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="mb-2 font-semibold">Ketentuan</div>
                    <ul class="space-y-1 text-zinc-600 dark:text-zinc-400">
                        @foreach ($k['termin'] as $i => $t)
                            <li>Termin {{ $i + 1 }}: {{ $t['bayar'] }}% saat progres {{ $t['progres'] }}%</li>
                        @endforeach
                        <li>Retensi {{ $k['retensi'] }}% · pemeliharaan {{ $k['masa_pemeliharaan'] }} hari · denda {{ $k['denda_permil'] }}‰/hari · PPh {{ $k['pph'] }}%</li>
                    </ul>
                    @if ($spk->catatan) <p class="mt-3 text-zinc-600 dark:text-zinc-400">{{ $spk->catatan }}</p> @endif
                </div>
                @endunless
            </div>
        </div>

        <flux:modal name="tolak-spk" class="w-full md:w-md">
            <form wire:submit="tolak" class="space-y-4">
                <flux:heading size="lg">Tolak permintaan SPK</flux:heading>
                <flux:textarea wire:model="alasanTolak" label="Alasan" rows="3" placeholder="Supaya Teknik tahu apa yang perlu diperbaiki" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="danger">Tolak</flux:button>
                </div>
            </form>
        </flux:modal>
    </div>
</section>
