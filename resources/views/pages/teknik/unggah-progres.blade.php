<?php

use App\Models\Master\ProgresTeknikUnggahan;
use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Services\ProgresTeknikService;
use App\Support\ProyekAktif;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Unggah Excel progres mingguan Admin Teknik (10 Des 2026) — sumber progres
 * bangunan dan LOT di Data Rumah, menggantikan unggahan Matrix.
 *
 * Berkas dibaca begitu dipilih; Data Rumah baru berubah setelah pratinjaunya
 * diperiksa dan disimpan.
 */
new #[Title('Unggah Progres — Teknik')] class extends Component
{
    use WithFileUploads;

    #[Url(as: 'proyek')]
    public ?int $selectedProyekId = null;

    public $berkas = null;

    /** Keadaan lapangan per tanggal ini — terisi dari nama berkas bila tertulis di sana. */
    public string $tanggal = '';

    /** berubah | semua */
    public string $tampil = 'berubah';

    /**
     * Hasil baca berkas. Dikunci: yang disimpan harus persis yang dibaca server,
     * bukan isian yang bisa diubah dari peramban.
     *
     * @var array{unit?: list<array<string, mixed>>, tidak_terbaca?: list<array<string, string>>, sheet_dilewati?: list<string>}
     */
    #[Locked]
    public array $bacaan = [];

    #[Locked]
    public string $namaBerkas = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('teknik.rumah.update'), 403);

        $this->selectedProyekId = ProyekAktif::sinkron($this->selectedProyekId);
    }

    #[On('active-proyek-changed')]
    public function syncFromGlobalPicker(int $proyekId): void
    {
        $this->selectedProyekId = $proyekId;
    }

    public function updatedBerkas(): void
    {
        $this->reset('bacaan', 'namaBerkas', 'tampil');

        $this->validate(
            ['berkas' => ['required', 'file', 'mimes:xlsx,xls', 'max:20480']],
            [],
            ['berkas' => 'berkas progres'],
        );

        try {
            $bacaan = app(ProgresTeknikService::class)->baca($this->berkas->getRealPath());
        } catch (Throwable $e) {
            report($e);
            $this->addError('berkas', __('Berkas tidak bisa dibuka sebagai Excel. Simpan ulang sebagai .xlsx lalu coba lagi.'));

            return;
        }

        if ($bacaan['unit'] === []) {
            $this->addError('berkas', __('Tidak ada progres per unit di berkas ini. Yang dibaca adalah sheet yang punya baris judul "Blok | No." dan baris "JUMLAH TOTAL".'));

            return;
        }

        $this->bacaan = $bacaan;
        $this->namaBerkas = $this->berkas->getClientOriginalName();
        $this->tanggal = ProgresTeknikService::tanggalDariNamaBerkas($this->namaBerkas) ?? now()->toDateString();
    }

    public function batal(): void
    {
        $this->reset('berkas', 'bacaan', 'namaBerkas', 'tanggal', 'tampil');
        $this->resetErrorBag();
    }

    public function simpan(): void
    {
        abort_unless(Auth::user()?->can('teknik.rumah.update'), 403);

        $this->validate(
            ['tanggal' => ['required', 'date', 'before_or_equal:today']],
            ['tanggal.before_or_equal' => __('Tanggal progres tidak boleh melewati hari ini.')],
            ['tanggal' => 'tanggal progres'],
        );

        if ($this->bacaan === [] || ! $this->selectedProyekId) {
            return;
        }

        // Berkas aslinya disimpan sebagai jejak; kalau berkas sementara sudah hilang, simpan tetap jalan.
        $path = rescue(fn () => $this->berkas?->store('progres-teknik', 'private'), null, false);

        $unggahan = app(ProgresTeknikService::class)->simpan(
            $this->selectedProyekId, $this->bacaan, $this->tanggal, $this->namaBerkas, $path ?: null, Auth::id(),
        );

        $this->batal();

        Flux::toast(variant: 'success', heading: __('Progres tersimpan'), text: __(':jumlah unit diperbarui di Data Rumah, progres per :tanggal.', [
            'jumlah' => $unggahan->jumlah_diperbarui,
            'tanggal' => $unggahan->tanggal_progres->translatedFormat('d M Y'),
        ]));
    }

    public function with(): array
    {
        $proyekId = $this->selectedProyekId;
        $riwayat = $proyekId
            ? ProgresTeknikUnggahan::with('uploadedBy')->where('proyek_id', $proyekId)->latest('id')->take(8)->get()
            : collect();

        return [
            'proyek' => $proyekId ? Proyek::find($proyekId) : null,
            'pratinjau' => $this->bacaan !== [] && $proyekId
                ? app(ProgresTeknikService::class)->pratinjau($proyekId, $this->bacaan)
                : null,
            'terakhir' => $riwayat->first(),
            'riwayat' => $riwayat,
        ];
    }
}; ?>

@php
    $persen = fn ($v) => Rumah::teksPersen($v);
    $kartu = 'rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900';
    $judulKartu = 'border-b border-zinc-200 px-5 py-3 dark:border-zinc-700';
@endphp

<section class="w-full">
    <div class="mx-auto max-w-5xl px-4 py-6 sm:px-6 lg:px-8">

        {{-- HEADER --}}
        <div class="mb-6 flex items-center gap-3">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-cyan-500 to-cyan-700 text-white shadow-sm">
                <flux:icon.arrow-up-tray class="size-6" />
            </div>
            <div class="min-w-0">
                <flux:heading size="xl">{{ __('Unggah Progres') }}</flux:heading>
                <flux:subheading>{{ __('Progres, LOT, subcon, dan SPK per unit dari Excel mingguan Teknik') }}</flux:subheading>
            </div>
        </div>

        @if (! $proyek)
            <div class="{{ $kartu }} px-5 py-10 text-center text-sm text-zinc-500">
                {{ __('Pilih proyek dulu di tombol "Pilih Proyek" pada menu samping.') }}
            </div>
        @else
            <div class="flex flex-col gap-4">

                {{-- ===== YANG SEDANG BERLAKU ===== --}}
                <div class="{{ $kartu }}">
                    <div class="{{ $judulKartu }}">
                        <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Progres yang sedang berlaku') }} · {{ $proyek->nama_proyek }}</h3>
                    </div>
                    @if ($terakhir)
                        <div class="grid grid-cols-2 gap-x-6 gap-y-4 px-5 py-4 sm:grid-cols-3">
                            <div>
                                <div class="text-[10px] font-bold uppercase tracking-wider text-zinc-500">{{ __('Keadaan per') }}</div>
                                <div class="mt-0.5 text-sm font-semibold text-zinc-900 dark:text-white">{{ $terakhir->tanggal_progres->translatedFormat('d M Y') }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] font-bold uppercase tracking-wider text-zinc-500">{{ __('Unit di berkas') }}</div>
                                <div class="mt-0.5 font-mono text-sm font-bold tabular-nums text-zinc-900 dark:text-white">{{ $terakhir->jumlah_unit }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] font-bold uppercase tracking-wider text-zinc-500">{{ __('Diperbarui saat itu') }}</div>
                                <div class="mt-0.5 font-mono text-sm font-bold tabular-nums text-zinc-900 dark:text-white">{{ $terakhir->jumlah_diperbarui }}</div>
                            </div>
                        </div>
                        @php $ganda = $terakhir->dilewati['ganda'] ?? []; @endphp
                        @if ($ganda !== [])
                            <div class="border-t border-amber-200 bg-amber-50/60 px-5 py-2.5 text-xs text-amber-800 dark:border-amber-900/50 dark:bg-amber-950/20 dark:text-amber-300">
                                {{ __('Belum diperbarui karena tertulis di dua sheet dengan angka berbeda:') }}
                                <b>{{ collect($ganda)->pluck('kode')->implode(', ') }}</b>
                            </div>
                        @endif
                        <div class="border-t border-zinc-200 px-5 py-2.5 text-xs text-zinc-500 dark:border-zinc-700">
                            {{ $terakhir->nama_berkas }} · {{ __('diunggah') }} {{ $terakhir->created_at->translatedFormat('d M Y, H:i') }}
                            @if ($terakhir->uploadedBy)
                                {{ __('oleh') }} {{ $terakhir->uploadedBy->name }}
                            @endif
                        </div>
                    @else
                        <p class="px-5 py-6 text-center text-sm text-zinc-500">
                            {{ __('Belum ada unggahan progres. Angka di Data Rumah saat ini berasal dari Matrix.') }}
                        </p>
                    @endif
                </div>

                {{-- ===== PILIH BERKAS ===== --}}
                <div class="{{ $kartu }}">
                    <div class="{{ $judulKartu }}">
                        <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Unggah berkas baru') }}</h3>
                    </div>
                    <div class="flex flex-col gap-4 overflow-hidden px-5 py-4">
                        <div>
                            <flux:input type="file" wire:model="berkas" accept=".xlsx,.xls"
                                        :label="__('Berkas Excel progres (maks. 20 MB)')" />
                            <div wire:loading wire:target="berkas" class="mt-1.5 text-xs text-zinc-500">
                                {{ __('Membaca berkas…') }}
                            </div>
                        </div>

                        @unless ($pratinjau)
                            <div class="rounded-lg border border-cyan-200 bg-cyan-50 px-3 py-2.5 text-xs leading-relaxed text-cyan-900 dark:border-cyan-900 dark:bg-cyan-950/40 dark:text-cyan-200">
                                {{ __('Berkas diunggah apa adanya. Dari tiap sheet subkon diambil kode unit di baris Blok | No. dan total progresnya di baris JUMLAH TOTAL. LOT diambil dari nama sheet, mis. "Denny Lot 5A" → LOT 5.') }}
                                {{ __('Nomor SPK dan nama subcon diambil dari sheet REKAP dan ARSIP REKAP, lalu dipasangkan ke sheet subkonnya. Sheet BOBOT dan TIME SCHEDULE dilewati.') }}
                                {{ __('Tidak ada yang tersimpan sebelum pratinjau dikonfirmasi.') }}
                            </div>
                        @endunless
                    </div>
                </div>

                {{-- ===== PRATINJAU ===== --}}
                @if ($pratinjau)
                    @php
                        $j = $pratinjau['jumlah'];
                        $dilewati = count($pratinjau['ganda']) + count($pratinjau['tak_dikenal']) + count($pratinjau['tidak_terbaca']);
                        $berubah = collect($pratinjau['unit'])->filter(fn ($u) => $u['ubah_progres'] || $u['ubah_lot'] || $u['ubah_subcon']);
                        $baris = $tampil === 'semua' ? collect($pratinjau['unit']) : $berubah;
                        $warnaKeadaan = ['baru' => 'cyan', 'berubah' => 'amber', 'sama' => 'zinc', 'dilewati' => 'zinc'];
                        $labelKeadaan = ['baru' => __('Baru'), 'berubah' => __('Berubah'), 'sama' => __('Sama'), 'dilewati' => __('Dilewati')];
                        $subconBaru = collect($pratinjau['subcon'])->where('aksi', 'baru');
                        $subconRapikan = collect($pratinjau['subcon'])->where('aksi', 'rapikan');
                    @endphp

                    <div class="{{ $kartu }}">
                        <div class="{{ $judulKartu }} flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                            <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Pratinjau') }}</h3>
                            <span class="min-w-0 truncate text-xs text-zinc-500" title="{{ $namaBerkas }}">{{ $namaBerkas }}</span>
                        </div>

                        <div class="px-5 py-4">
                            <flux:input type="date" wire:model="tanggal" :label="__('Tanggal progres')" class="max-w-xs"
                                        :description="__('Keadaan lapangan per tanggal ini. Terisi dari nama berkas bila tertulis di sana.')" />
                            @if (strtotime($tanggal))
                                <div class="mt-1.5 text-xs font-semibold text-zinc-700 dark:text-zinc-300">
                                    {{ \Carbon\Carbon::parse($tanggal)->translatedFormat('l, d F Y') }}
                                </div>
                            @endif
                        </div>

                        <div class="grid grid-cols-2 gap-px border-y border-zinc-200 bg-zinc-200 md:grid-cols-3 lg:grid-cols-6 dark:border-zinc-700 dark:bg-zinc-700">
                            @foreach ([
                                [__('Progres naik'), $j['naik'], 'text-emerald-700 dark:text-emerald-400'],
                                [__('Progres turun'), $j['turun'], $j['turun'] > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-zinc-400'],
                                [__('LOT berubah'), $j['lot'], $j['lot'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-400'],
                                [__('Subcon berubah'), $j['subcon'], $j['subcon'] > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-400'],
                                [__('SPK baru · berubah'), $j['spk_baru'].' · '.$j['spk_berubah'], $j['spk_baru'] + $j['spk_berubah'] > 0 ? 'text-cyan-700 dark:text-cyan-400' : 'text-zinc-400'],
                                [__('Dilewati'), $dilewati, $dilewati > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-400'],
                            ] as [$label, $angka, $warna])
                                <div class="bg-white px-5 py-3 dark:bg-zinc-900">
                                    <div class="font-mono text-xl font-bold tabular-nums {{ $warna }}">{{ $angka }}</div>
                                    <div class="text-xs text-zinc-600 dark:text-zinc-400">{{ $label }}</div>
                                </div>
                            @endforeach
                        </div>

                        {{-- Master subcon yang ikut berubah: didaftarkan atau namanya dirapikan mengikuti REKAP. --}}
                        @if ($pratinjau['subcon'] !== [])
                            <div class="flex items-start gap-2 border-b border-cyan-200 bg-cyan-50 px-5 py-3 text-xs leading-relaxed text-cyan-900 dark:border-cyan-900 dark:bg-cyan-950/40 dark:text-cyan-200">
                                <flux:icon.user-group class="mt-0.5 size-4 shrink-0" />
                                <div>
                                    @if ($subconBaru->isNotEmpty())
                                        <p>{{ __('Subcon baru di master:') }} <b>{{ $subconBaru->pluck('nama')->implode(', ') }}</b></p>
                                    @endif
                                    @if ($subconRapikan->isNotEmpty())
                                        <p>{{ __('Nama subcon dirapikan mengikuti REKAP:') }}
                                            {{ $subconRapikan->map(fn ($s) => $s['lama'].' → '.$s['nama'])->implode(' · ') }}</p>
                                    @endif
                                </div>
                            </div>
                        @endif

                        {{-- Yang tidak ikut disimpan, beserta alasannya. --}}
                        @if ($dilewati > 0 || $pratinjau['sheet_dilewati'] !== [] || $pratinjau['spk_tanpa_sheet'] !== [] || $pratinjau['sheet_tanpa_spk'] !== [])
                            <div class="flex flex-col gap-2 border-b border-amber-200 bg-amber-50/60 px-5 py-3 text-xs leading-relaxed text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/20 dark:text-amber-200">
                                @foreach ($pratinjau['ganda'] as $g)
                                    <div class="flex items-start gap-2">
                                        <flux:icon.exclamation-triangle class="mt-0.5 size-4 shrink-0" />
                                        <p>
                                            <b>{{ $g['kode'] }}</b> {{ __('tertulis di :n sheet dengan angka berbeda —', ['n' => count($g['isi'])]) }}
                                            {{ collect($g['isi'])->map(fn ($i) => $i['sheet'].' '.$persen($i['progres']).'%')->implode(' · ') }}.
                                            {{ __('Unit ini tidak diperbarui sampai berkasnya dibetulkan.') }}
                                        </p>
                                    </div>
                                @endforeach
                                @if ($pratinjau['tak_dikenal'] !== [])
                                    <div class="flex items-start gap-2">
                                        <flux:icon.exclamation-triangle class="mt-0.5 size-4 shrink-0" />
                                        <details class="min-w-0">
                                            <summary class="cursor-pointer">{{ __(':n unit tidak ada di Data Rumah, dilewati.', ['n' => count($pratinjau['tak_dikenal'])]) }} <span class="underline">{{ __('Lihat daftar') }}</span></summary>
                                            <p class="mt-1">{{ collect($pratinjau['tak_dikenal'])->map(fn ($u) => $u['kode'].' ('.$u['sheet'].')')->implode(', ') }}</p>
                                        </details>
                                    </div>
                                @endif
                                @if ($pratinjau['tidak_terbaca'] !== [])
                                    <div class="flex items-start gap-2">
                                        <flux:icon.exclamation-triangle class="mt-0.5 size-4 shrink-0" />
                                        <details class="min-w-0">
                                            <summary class="cursor-pointer">{{ __(':n unit angka totalnya kosong atau bukan 0–100, dilewati.', ['n' => count($pratinjau['tidak_terbaca'])]) }} <span class="underline">{{ __('Lihat daftar') }}</span></summary>
                                            <p class="mt-1">{{ collect($pratinjau['tidak_terbaca'])->map(fn ($u) => $u['kode'].' ('.$u['sheet'].')')->implode(', ') }}</p>
                                        </details>
                                    </div>
                                @endif
                                @if ($pratinjau['spk_tanpa_sheet'] !== [])
                                    <div class="flex items-start gap-2">
                                        <flux:icon.exclamation-triangle class="mt-0.5 size-4 shrink-0" />
                                        <p>
                                            {{ __('SPK di REKAP yang tidak ditemukan sheet progresnya, tidak dicatat:') }}
                                            <b>{{ collect($pratinjau['spk_tanpa_sheet'])->map(fn ($s) => 'Lot '.$s['lot'].' '.$s['subcon'])->implode(', ') }}</b>
                                        </p>
                                    </div>
                                @endif
                                @if ($pratinjau['sheet_tanpa_spk'] !== [])
                                    <div class="flex items-start gap-2">
                                        <flux:icon.information-circle class="mt-0.5 size-4 shrink-0" />
                                        <p>
                                            {{ __('Sheet yang tidak ditemukan baris SPK-nya di REKAP — progresnya tetap disimpan, SPK & subcon tidak:') }}
                                            {{ implode(', ', $pratinjau['sheet_tanpa_spk']) }}
                                        </p>
                                    </div>
                                @endif
                                @if ($pratinjau['sheet_dilewati'] !== [])
                                    <div class="flex items-start gap-2">
                                        <flux:icon.information-circle class="mt-0.5 size-4 shrink-0" />
                                        <p>
                                            {{ __('Sheet tanpa baris Blok | No. atau JUMLAH TOTAL, dilewati:') }}
                                            {{ implode(', ', $pratinjau['sheet_dilewati']) }}
                                        </p>
                                    </div>
                                @endif
                            </div>
                        @endif

                        <div class="flex flex-wrap items-center gap-1 px-5 pt-3">
                            @foreach ([
                                'berubah' => __('Unit berubah').' ('.$berubah->count().')',
                                'semua' => __('Semua unit').' ('.count($pratinjau['unit']).')',
                                'spk' => __('SPK').' ('.count($pratinjau['spk']).')',
                            ] as $kode => $label)
                                <button type="button" wire:click="$set('tampil', '{{ $kode }}')"
                                        @class([
                                            'rounded-full px-3 py-1 text-xs font-semibold transition',
                                            'bg-cyan-500 text-white' => $tampil === $kode,
                                            'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800' => $tampil !== $kode,
                                        ])>{{ $label }}</button>
                            @endforeach
                        </div>

                        <div class="mt-2 overflow-auto border-t border-zinc-200 dark:border-zinc-700" style="max-height: 28rem">
                            @if ($tampil === 'spk')
                                <table class="w-full text-sm">
                                    <thead class="sticky top-0 z-10 bg-zinc-50 text-[10px] uppercase tracking-wider text-zinc-500 dark:bg-zinc-800">
                                        <tr>
                                            <th class="px-5 py-2 text-left font-bold">{{ __('SPK') }}</th>
                                            <th class="px-3 py-2 text-left font-bold">{{ __('Subcon') }}</th>
                                            <th class="px-3 py-2 text-right font-bold">{{ __('Unit') }}</th>
                                            <th class="px-5 py-2 text-left font-bold">{{ __('Keadaan') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        @foreach ($pratinjau['spk'] as $s)
                                            <tr wire:key="spk-{{ $s['nomor'] }}">
                                                <td class="px-5 py-2">
                                                    <div class="whitespace-nowrap font-mono text-xs font-semibold">{{ $s['nomor'] }}</div>
                                                    <div class="text-xs text-zinc-500">{{ $s['judul'] }}</div>
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2">{{ $s['subcon'] }}</td>
                                                <td class="px-3 py-2 text-right font-mono tabular-nums" title="{{ implode(', ', $s['unit']) }}">{{ count($s['unit']) }}</td>
                                                <td class="px-5 py-2">
                                                    <flux:badge size="sm" :color="$warnaKeadaan[$s['keadaan']]">{{ $labelKeadaan[$s['keadaan']] }}</flux:badge>
                                                    @if ($s['perubahan'] !== [])
                                                        <div class="mt-0.5 text-xs text-zinc-500">{{ implode(' · ', $s['perubahan']) }}</div>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @else
                                <table class="w-full text-sm">
                                    <thead class="sticky top-0 z-10 bg-zinc-50 text-[10px] uppercase tracking-wider text-zinc-500 dark:bg-zinc-800">
                                        <tr>
                                            <th class="px-5 py-2 text-left font-bold">{{ __('Unit') }}</th>
                                            <th class="px-3 py-2 text-right font-bold">{{ __('Progres') }}</th>
                                            <th class="px-3 py-2 text-right font-bold">{{ __('LOT') }}</th>
                                            <th class="px-3 py-2 text-left font-bold">{{ __('Subcon') }}</th>
                                            <th class="px-5 py-2 text-left font-bold">{{ __('Sheet') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        @forelse ($baris as $u)
                                            @php $selisih = $u['progres_baru'] - $u['progres_lama']; @endphp
                                            <tr wire:key="pratinjau-{{ $u['kode'] }}">
                                                <td class="whitespace-nowrap px-5 py-2 font-mono font-semibold">{{ $u['kode'] }}</td>
                                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">
                                                    @if ($u['ubah_progres'])
                                                        <span class="text-zinc-400">{{ $persen($u['progres_lama']) }}</span>
                                                        <span class="text-zinc-400">→</span>
                                                        <span class="font-bold text-zinc-900 dark:text-white">{{ $persen($u['progres_baru']) }}%</span>
                                                        <span @class([
                                                            'ml-1 text-xs',
                                                            'text-emerald-700 dark:text-emerald-400' => $selisih > 0,
                                                            'font-bold text-rose-600 dark:text-rose-400' => $selisih < 0,
                                                        ])>{{ $selisih > 0 ? '+' : '−' }}{{ $persen(abs($selisih)) }}</span>
                                                    @else
                                                        <span class="text-zinc-500">{{ $persen($u['progres_baru']) }}%</span>
                                                    @endif
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">
                                                    @if ($u['ubah_lot'])
                                                        <span class="text-zinc-400">{{ $u['lot_lama'] ?? '—' }} →</span>
                                                        <span class="font-bold text-amber-700 dark:text-amber-400">{{ $u['lot_baru'] }}</span>
                                                    @else
                                                        <span class="text-zinc-500">{{ $u['lot_baru'] ?? '—' }}</span>
                                                    @endif
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-2 text-xs">
                                                    @if ($u['ubah_subcon'])
                                                        <span class="text-zinc-400">{{ $u['subcon_lama'] ?? '—' }} →</span>
                                                        <span class="font-bold text-amber-700 dark:text-amber-400">{{ $u['subcon_baru'] }}</span>
                                                    @else
                                                        <span class="text-zinc-500">{{ $u['subcon_baru'] ?? '—' }}</span>
                                                    @endif
                                                </td>
                                                <td class="max-w-56 truncate px-5 py-2 text-xs text-zinc-500" title="{{ $u['sheet'] }}">{{ $u['sheet'] }}</td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="5" class="px-5 py-8 text-center text-sm text-zinc-500">
                                                    {{ __('Semua unit sudah sama dengan Data Rumah.') }}
                                                </td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            @endif
                        </div>

                        {{-- Ringkasan yang akan ditulis, dibaca sebelum menekan konfirmasi. --}}
                        <div class="border-t border-zinc-200 px-5 py-3 text-xs leading-relaxed text-zinc-600 dark:border-zinc-700 dark:text-zinc-400">
                            @if ($j['perubahan'] > 0)
                                {{ __('Yang akan disimpan:') }}
                                <b class="text-zinc-900 dark:text-white">{{ __(':n unit', ['n' => $j['diperbarui']]) }}</b>
                                {{ __('di Data Rumah (:p progres, :l LOT, :s subcon),', ['p' => $j['naik'] + $j['turun'], 'l' => $j['lot'], 's' => $j['subcon']]) }}
                                <b class="text-zinc-900 dark:text-white">{{ __(':n SPK baru', ['n' => $j['spk_baru']]) }}</b>,
                                <b class="text-zinc-900 dark:text-white">{{ __(':n SPK berubah', ['n' => $j['spk_berubah']]) }}</b>,
                                {{ __('dan') }}
                                <b class="text-zinc-900 dark:text-white">{{ __(':n subcon', ['n' => $j['subcon_baru'] + $j['subcon_rapikan']]) }}</b>
                                {{ __('di master.') }}
                            @else
                                {{ __('Semua isi berkas sudah sama dengan yang tercatat. Tidak ada yang perlu disimpan.') }}
                            @endif
                        </div>

                        <div class="flex flex-col-reverse gap-2 border-t border-zinc-200 px-5 py-3 sm:flex-row sm:items-center sm:justify-end dark:border-zinc-700">
                            <flux:button variant="ghost" wire:click="batal">{{ __('Batal') }}</flux:button>
                            <flux:button variant="primary" icon="check" wire:click="simpan" wire:loading.attr="disabled"
                                         :disabled="$j['perubahan'] === 0">
                                {{ __('Konfirmasi & simpan') }}
                            </flux:button>
                        </div>
                    </div>
                @endif

                {{-- ===== RIWAYAT ===== --}}
                @if ($riwayat->isNotEmpty())
                    <div class="{{ $kartu }}">
                        <div class="{{ $judulKartu }}">
                            <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Riwayat unggahan') }}</h3>
                        </div>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead class="bg-zinc-50 text-[10px] uppercase tracking-wider text-zinc-500 dark:bg-zinc-800">
                                    <tr>
                                        <th class="px-5 py-2.5 text-left font-bold">{{ __('Progres per') }}</th>
                                        <th class="px-3 py-2.5 text-left font-bold">{{ __('Berkas') }}</th>
                                        <th class="px-3 py-2.5 text-right font-bold">{{ __('Diperbarui') }}</th>
                                        <th class="px-5 py-2.5 text-left font-bold">{{ __('Diunggah') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                    @foreach ($riwayat as $r)
                                        <tr wire:key="riwayat-{{ $r->id }}">
                                            <td class="whitespace-nowrap px-5 py-2.5 font-medium text-zinc-900 dark:text-white">{{ $r->tanggal_progres->translatedFormat('d M Y') }}</td>
                                            <td class="max-w-56 truncate px-3 py-2.5 text-xs text-zinc-600 dark:text-zinc-400" title="{{ $r->nama_berkas }}">{{ $r->nama_berkas }}</td>
                                            <td class="whitespace-nowrap px-3 py-2.5 text-right font-mono tabular-nums">
                                                {{ $r->jumlah_diperbarui }}<span class="text-zinc-400">/{{ $r->jumlah_unit }}</span>
                                            </td>
                                            <td class="whitespace-nowrap px-5 py-2.5 text-xs text-zinc-500">
                                                {{ $r->created_at->translatedFormat('d M Y, H:i') }}
                                                @if ($r->uploadedBy)
                                                    <div>{{ $r->uploadedBy->name }}</div>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </div>
        @endif
    </div>
</section>
