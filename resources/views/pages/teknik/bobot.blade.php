<?php

use App\Models\Master\TipeRumah;
use App\Models\Teknik\BobotPekerjaanVersi;
use App\Services\BobotPekerjaanService;
use App\Support\ProyekAktif;
use App\Support\TahapProgres;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Bobot Pekerjaan per tipe rumah — dasar checklist pengawas dan kurva-S SPK
 * (meniru template bobot Opname Teknik Delta). Disimpan utuh per tipe dan dicatat
 * sebagai versi; SPK yang sudah terbit memakai salinannya sendiri.
 */
new #[Title('Bobot Pekerjaan')] class extends Component {
    use WithFileUploads;

    #[Url(as: 'proyek')]
    public ?int $proyekId = null;

    #[Url(as: 'tipe')]
    public ?int $tipeId = null;

    /** @var list<array{kode: ?string, nama: string, items: list<array<string, mixed>>}> */
    public array $grup = [];

    public bool $berubah = false;

    public string $hargaBorongan = '';

    public $berkas = null;

    public ?int $salinDari = null;

    public ?int $pecahanGrup = null;

    public ?int $pecahanItem = null;

    /** @var list<array{persen: int|string, nama: string}> */
    public array $pecahan = [];

    public function mount(): void
    {
        $this->proyekId = ProyekAktif::sinkron($this->proyekId);
        $this->pilihTipeAwal();
    }

    #[On('active-proyek-changed')]
    public function syncProyek(int $proyekId): void
    {
        $this->proyekId = $proyekId;
        $this->tipeId = null;
        $this->pilihTipeAwal();
    }

    private function pilihTipeAwal(): void
    {
        $ada = $this->tipeId && TipeRumah::where('proyek_id', $this->proyekId)->whereKey($this->tipeId)->exists();
        $this->tipeId = $ada ? $this->tipeId : TipeRumah::where('proyek_id', $this->proyekId)->orderBy('tipe')->value('id');
        $this->muat();
    }

    public function updatedTipeId(): void
    {
        $this->muat();
    }

    public function updated(string $properti): void
    {
        if (str_starts_with($properti, 'grup')) {
            $this->berubah = true;
        }
    }

    private function tipe(): ?TipeRumah
    {
        return $this->tipeId ? TipeRumah::where('proyek_id', $this->proyekId)->find($this->tipeId) : null;
    }

    private function muat(): void
    {
        $tipe = $this->tipe();
        $this->grup = $tipe ? app(BobotPekerjaanService::class)->isi($tipe) : [];
        $this->hargaBorongan = $tipe && (float) $tipe->harga_borongan > 0 ? number_format((float) $tipe->harga_borongan, 0, ',', '.') : '';
        $this->berubah = false;
        $this->resetErrorBag();
    }

    private function izin(): void
    {
        abort_unless(Auth::user()?->can('teknik.bobot.kelola'), 403);
    }

    public function batal(): void
    {
        $this->muat();
    }

    public function tambahGrup(): void
    {
        $this->izin();
        $kode = self::romawi(count($this->grup) + 1);
        $this->grup[] = ['kode' => $kode, 'nama' => '', 'items' => [$this->itemKosong()]];
        $this->berubah = true;
    }

    public function hapusGrup(int $gi): void
    {
        $this->izin();
        unset($this->grup[$gi]);
        $this->grup = array_values($this->grup);
        $this->berubah = true;
    }

    public function tambahItem(int $gi): void
    {
        $this->izin();
        $this->grup[$gi]['items'][] = $this->itemKosong();
        $this->berubah = true;
    }

    public function hapusItem(int $gi, int $ii): void
    {
        $this->izin();
        unset($this->grup[$gi]['items'][$ii]);
        $this->grup[$gi]['items'] = array_values($this->grup[$gi]['items']);
        $this->berubah = true;
    }

    private function itemKosong(): array
    {
        return ['nama' => '', 'bobot' => 0, 'minggu_ke' => 1, 'durasi_minggu' => 1, 'pecahan' => null];
    }

    public function simpan(): void
    {
        $layanan = app(BobotPekerjaanService::class);
        $this->izin();
        $tipe = $this->tipe();
        abort_unless($tipe, 404);

        $this->validate([
            'grup' => ['array'],
            'grup.*.nama' => ['required', 'string', 'max:150'],
            'grup.*.kode' => ['nullable', 'string', 'max:10'],
            'grup.*.items' => ['required', 'array', 'min:1'],
            'grup.*.items.*.nama' => ['required', 'string', 'max:200'],
            'grup.*.items.*.bobot' => ['required', 'numeric', 'min:0', 'max:100'],
            'grup.*.items.*.minggu_ke' => ['required', 'integer', 'min:1', 'max:104'],
            'grup.*.items.*.durasi_minggu' => ['required', 'integer', 'min:1', 'max:104'],
        ], [
            'grup.*.items.required' => 'Grup harus punya minimal satu pekerjaan.',
        ], [
            'grup.*.nama' => 'nama grup',
            'grup.*.items.*.nama' => 'nama pekerjaan',
            'grup.*.items.*.bobot' => 'bobot',
            'grup.*.items.*.minggu_ke' => 'minggu mulai',
            'grup.*.items.*.durasi_minggu' => 'durasi',
        ]);

        $layanan->simpan($tipe, $this->grup, 'Edit manual', Auth::id());
        $this->muat();

        $total = BobotPekerjaanService::total($this->grup);
        Flux::toast(variant: abs($total - 100) < 0.01 ? 'success' : 'warning',
            text: 'Bobot '.$tipe->tipe.' tersimpan'.(abs($total - 100) < 0.01 ? '.' : ' — total masih '.self::angka($total).'%, idealnya 100%.'));
    }

    public function simpanHarga(): void
    {
        $this->izin();
        $tipe = $this->tipe();
        abort_unless($tipe, 404);

        $nilai = (float) str_replace(['.', ' ', 'Rp'], '', $this->hargaBorongan);
        $tipe->update(['harga_borongan' => max(0, $nilai), 'updated_by_user_id' => Auth::id()]);
        $this->hargaBorongan = $nilai > 0 ? number_format($nilai, 0, ',', '.') : '';
        Flux::toast(variant: 'success', text: 'Harga borongan '.$tipe->tipe.' tersimpan.');
    }

    public function impor(): void
    {
        $layanan = app(BobotPekerjaanService::class);
        $this->izin();
        $tipe = $this->tipe();
        abort_unless($tipe, 404);

        $this->validate(['berkas' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240']], [], ['berkas' => 'berkas Time Schedule']);

        try {
            $total = $layanan->imporTimeSchedule($tipe, $this->berkas->getRealPath(), Auth::id());
        } catch (RuntimeException $e) {
            $this->addError('berkas', $e->getMessage());

            return;
        }

        $this->reset('berkas');
        Flux::modal('impor-bobot')->close();
        $this->muat();
        Flux::toast(variant: 'success', text: 'Time Schedule terbaca — total bobot '.self::angka($total).'%.');
    }

    public function salin(): void
    {
        $layanan = app(BobotPekerjaanService::class);
        $this->izin();
        $tujuan = $this->tipe();
        $sumber = $this->salinDari ? TipeRumah::where('proyek_id', $this->proyekId)->find($this->salinDari) : null;
        abort_unless($tujuan && $sumber && $sumber->id !== $tujuan->id, 404);

        $layanan->salinDari($sumber, $tujuan, Auth::id());
        $this->reset('salinDari');
        Flux::modal('salin-bobot')->close();
        $this->muat();
        Flux::toast(variant: 'success', text: 'Bobot '.$sumber->tipe.' disalin ke '.$tujuan->tipe.'.');
    }

    public function pulihkan(int $versiId): void
    {
        $layanan = app(BobotPekerjaanService::class);
        $this->izin();
        $versi = BobotPekerjaanVersi::where('tipe_rumah_id', $this->tipeId)->findOrFail($versiId);
        $layanan->pulihkan($versi, Auth::id());
        Flux::modal('versi-bobot')->close();
        $this->muat();
        Flux::toast(variant: 'success', text: 'Versi '.$versi->created_at->format('d/m/Y H:i').' dipulihkan.');
    }

    public function bukaPecahan(int $gi, int $ii): void
    {
        $this->pecahanGrup = $gi;
        $this->pecahanItem = $ii;
        $this->pecahan = $this->grup[$gi]['items'][$ii]['pecahan'] ?? [];
        $this->resetErrorBag('pecahan');
        Flux::modal('pecahan')->show();
    }

    public function tambahLangkah(): void
    {
        $this->pecahan[] = ['persen' => '', 'nama' => ''];
    }

    public function hapusLangkah(int $i): void
    {
        unset($this->pecahan[$i]);
        $this->pecahan = array_values($this->pecahan);
    }

    public function simpanPecahan(): void
    {
        $this->validate([
            'pecahan.*.persen' => ['required', 'integer', 'min:1', 'max:100', 'distinct'],
            'pecahan.*.nama' => ['required', 'string', 'max:60'],
        ], [], ['pecahan.*.persen' => 'persen', 'pecahan.*.nama' => 'nama langkah']);

        $langkah = collect($this->pecahan)
            ->map(fn ($p) => ['persen' => (int) $p['persen'], 'nama' => trim($p['nama'])])
            ->sortBy('persen')->values()->all();

        $this->grup[$this->pecahanGrup]['items'][$this->pecahanItem]['pecahan'] = $langkah ?: null;
        $this->berubah = true;
        Flux::modal('pecahan')->close();
    }

    /** Penomoran romawi untuk grup baru (I, II, III…). */
    private static function romawi(int $n): string
    {
        $hasil = '';

        foreach (['X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1] as $huruf => $nilai) {
            while ($n >= $nilai) {
                $hasil .= $huruf;
                $n -= $nilai;
            }
        }

        return $hasil;
    }

    public static function angka(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', '.'), '0'), ',');
    }

    public function with(): array
    {
        $tipeList = $this->proyekId ? TipeRumah::where('proyek_id', $this->proyekId)->orderBy('tipe')->get(['id', 'tipe']) : collect();

        return [
            'tipeList' => $tipeList,
            'tipe' => $this->tipe(),
            'total' => BobotPekerjaanService::total($this->grup),
            'versi' => $this->tipeId ? BobotPekerjaanVersi::with('user:id,name')->where('tipe_rumah_id', $this->tipeId)->latest('id')->get() : collect(),
        ];
    }
}; ?>

<section class="w-full">
    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="mb-6 flex items-start gap-3 sm:items-center">
            <div class="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-linear-to-br from-amber-500 to-orange-600 text-white shadow-sm">
                <flux:icon.scale class="size-6" />
            </div>
            <div>
                <flux:heading size="xl">Bobot Pekerjaan</flux:heading>
                <flux:subheading>Bobot tiap pekerjaan per tipe rumah — dasar checklist pengawas dan kurva-S SPK.</flux:subheading>
            </div>
        </div>

        @if (! $proyekId)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                Pilih proyek dulu di picker "Proyek Aktif" pada sidebar kiri.
            </div>
        @elseif ($tipeList->isEmpty())
            <div class="rounded-lg border border-zinc-200 bg-white p-6 text-center text-sm text-zinc-500 dark:border-zinc-700 dark:bg-zinc-900">
                Proyek ini belum punya tipe rumah.
            </div>
        @else
            {{-- PILIH TIPE + HARGA BORONGAN + AKSI --}}
            <div class="mb-4 grid gap-3 rounded-lg border border-zinc-200 bg-white p-4 sm:grid-cols-[minmax(0,16rem)_minmax(0,14rem)_1fr] sm:items-end dark:border-zinc-700 dark:bg-zinc-900">
                <flux:select wire:model.live="tipeId" label="Tipe rumah">
                    @foreach ($tipeList as $t)
                        <flux:select.option value="{{ $t->id }}">{{ $t->tipe }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="hargaBorongan" wire:blur="simpanHarga" wire:keydown.enter="simpanHarga" label="Harga borongan / unit (Rp)" inputmode="numeric" placeholder="0" />
                <div class="flex flex-wrap gap-2 sm:justify-end">
                    <flux:modal.trigger name="impor-bobot"><flux:button size="sm" icon="arrow-up-tray">Impor Time Schedule</flux:button></flux:modal.trigger>
                    <flux:modal.trigger name="salin-bobot"><flux:button size="sm" icon="document-duplicate">Salin dari tipe lain</flux:button></flux:modal.trigger>
                    <flux:modal.trigger name="versi-bobot"><flux:button size="sm" icon="clock">Riwayat ({{ $versi->count() }})</flux:button></flux:modal.trigger>
                </div>
            </div>

            {{-- RINGKASAN TOTAL --}}
            @php $pas = abs($total - 100) < 0.01; @endphp
            <div class="mb-3 flex flex-wrap items-center gap-3">
                <div @class([
                    'rounded-lg border px-3 py-1.5 text-sm font-semibold tabular-nums',
                    'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300' => $pas,
                    'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-300' => ! $pas,
                ])>
                    Total bobot {{ $this->angka($total) }}% {{ $pas ? '✓' : '— idealnya 100%' }}
                </div>
                <span class="text-xs text-zinc-500">{{ count($grup) }} grup · {{ collect($grup)->sum(fn ($g) => count($g['items'])) }} pekerjaan</span>
                @if ($berubah)
                    <span class="ml-auto flex items-center gap-2">
                        <span class="text-xs font-semibold text-amber-700 dark:text-amber-400">Ada perubahan belum disimpan</span>
                        <flux:button size="sm" variant="ghost" wire:click="batal">Batal</flux:button>
                        <flux:button size="sm" variant="primary" wire:click="simpan">Simpan bobot</flux:button>
                    </span>
                @endif
            </div>

            {{-- EDITOR --}}
            <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 text-left text-[10px] font-semibold uppercase text-zinc-500 dark:bg-zinc-800">
                            <tr>
                                <th class="w-14 px-3 py-2">No</th>
                                <th class="px-3 py-2">Pekerjaan</th>
                                <th class="w-28 px-3 py-2 text-right">Bobot %</th>
                                <th class="w-24 px-3 py-2 text-right">Minggu ke</th>
                                <th class="w-24 px-3 py-2 text-right">Durasi</th>
                                <th class="px-3 py-2">Tahap checklist</th>
                                <th class="w-20 px-3 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @forelse ($grup as $gi => $g)
                                <tr wire:key="g-{{ $gi }}" class="bg-zinc-50/70 dark:bg-zinc-800/40">
                                    <td class="px-3 py-2">
                                        <input wire:model.blur="grup.{{ $gi }}.kode" class="w-12 rounded border border-transparent bg-transparent px-1 py-0.5 font-mono text-xs font-bold hover:border-zinc-300 focus:border-zinc-400 dark:hover:border-zinc-600" />
                                    </td>
                                    <td class="px-3 py-2" colspan="1">
                                        <input wire:model.blur="grup.{{ $gi }}.nama" placeholder="Nama grup pekerjaan"
                                               class="w-full rounded border border-transparent bg-transparent px-1 py-0.5 text-xs font-bold uppercase hover:border-zinc-300 focus:border-zinc-400 dark:hover:border-zinc-600" />
                                        @error("grup.$gi.nama") <p class="text-[10px] text-rose-600">{{ $message }}</p> @enderror
                                        @error("grup.$gi.items") <p class="text-[10px] text-rose-600">{{ $message }}</p> @enderror
                                    </td>
                                    <td class="px-3 py-2 text-right font-mono text-xs font-bold tabular-nums">
                                        {{ $this->angka(collect($g['items'])->sum(fn ($i) => (float) ($i['bobot'] ?? 0))) }}
                                    </td>
                                    <td colspan="3"></td>
                                    <td class="px-3 py-2 text-right whitespace-nowrap">
                                        <button type="button" wire:click="tambahItem({{ $gi }})" title="Tambah pekerjaan" class="rounded p-1 text-zinc-500 hover:bg-zinc-200 dark:hover:bg-zinc-700"><flux:icon.plus class="size-4" /></button>
                                        <button type="button" wire:click="hapusGrup({{ $gi }})" wire:confirm="Hapus grup ini beserta pekerjaannya?" title="Hapus grup" class="rounded p-1 text-zinc-400 hover:bg-rose-50 hover:text-rose-600 dark:hover:bg-rose-950/40"><flux:icon.trash class="size-4" /></button>
                                    </td>
                                </tr>
                                @foreach ($g['items'] as $ii => $it)
                                    @php
                                        $tahap = TahapProgres::untuk((float) ($it['bobot'] ?? 0), (int) ($it['durasi_minggu'] ?? 1), $it['pecahan'] ?? null);
                                        $bernama = ! empty($it['pecahan']);
                                    @endphp
                                    <tr wire:key="i-{{ $gi }}-{{ $ii }}">
                                        <td class="px-3 py-1.5 text-right font-mono text-xs text-zinc-400">{{ $ii + 1 }}</td>
                                        <td class="px-3 py-1.5">
                                            <input wire:model.blur="grup.{{ $gi }}.items.{{ $ii }}.nama" placeholder="Nama pekerjaan"
                                                   class="w-full min-w-48 rounded border border-zinc-200 bg-white px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-900" />
                                            @error("grup.$gi.items.$ii.nama") <p class="text-[10px] text-rose-600">{{ $message }}</p> @enderror
                                        </td>
                                        <td class="px-3 py-1.5">
                                            <input wire:model.blur="grup.{{ $gi }}.items.{{ $ii }}.bobot" type="number" step="0.0001" min="0"
                                                   class="w-24 rounded border border-zinc-200 bg-white px-2 py-1 text-right font-mono text-xs dark:border-zinc-700 dark:bg-zinc-900" />
                                        </td>
                                        <td class="px-3 py-1.5">
                                            <input wire:model.blur="grup.{{ $gi }}.items.{{ $ii }}.minggu_ke" type="number" min="1"
                                                   class="w-20 rounded border border-zinc-200 bg-white px-2 py-1 text-right font-mono text-xs dark:border-zinc-700 dark:bg-zinc-900" />
                                        </td>
                                        <td class="px-3 py-1.5">
                                            <input wire:model.blur="grup.{{ $gi }}.items.{{ $ii }}.durasi_minggu" type="number" min="1"
                                                   class="w-20 rounded border border-zinc-200 bg-white px-2 py-1 text-right font-mono text-xs dark:border-zinc-700 dark:bg-zinc-900" />
                                        </td>
                                        <td class="px-3 py-1.5">
                                            <button type="button" wire:click="bukaPecahan({{ $gi }}, {{ $ii }})" title="Atur langkah pengerjaan"
                                                    class="flex flex-wrap items-center gap-1 rounded px-1 py-0.5 text-left hover:bg-zinc-100 dark:hover:bg-zinc-800">
                                                @foreach ($tahap as $t)
                                                    <span @class([
                                                        'rounded px-1.5 py-0.5 text-[10px] font-semibold tabular-nums',
                                                        'bg-orange-100 text-orange-800 dark:bg-orange-950/50 dark:text-orange-300' => $bernama,
                                                        'bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400' => ! $bernama,
                                                    ])>{{ $bernama ? $t['persen'].'% '.$t['nama'] : $t['persen'].'%' }}</span>
                                                @endforeach
                                            </button>
                                        </td>
                                        <td class="px-3 py-1.5 text-right">
                                            <button type="button" wire:click="hapusItem({{ $gi }}, {{ $ii }})" title="Hapus pekerjaan" class="rounded p-1 text-zinc-400 hover:bg-rose-50 hover:text-rose-600 dark:hover:bg-rose-950/40"><flux:icon.x-mark class="size-4" /></button>
                                        </td>
                                    </tr>
                                @endforeach
                            @empty
                                <tr>
                                    <td colspan="7" class="px-3 py-12 text-center text-sm text-zinc-500">
                                        Tipe {{ $tipe?->tipe }} belum punya bobot pekerjaan. Impor dari Excel Time Schedule, salin dari tipe lain, atau tambah grup manual.
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <div class="border-t border-zinc-100 p-3 dark:border-zinc-800">
                    <flux:button size="sm" variant="ghost" icon="plus" wire:click="tambahGrup">Tambah grup</flux:button>
                </div>
            </div>
            <p class="mt-2 text-xs text-zinc-500">
                Tahap checklist abu-abu dihitung otomatis dari bobot × durasi (&gt; 15 → 4 tahap, &gt; 3 → 2 tahap, lainnya 1). Klik tahap untuk memberi langkah bernama, mis. Galian 25% → Cor 100%.
            </p>
        @endif

        {{-- IMPOR TIME SCHEDULE --}}
        <flux:modal name="impor-bobot" class="w-full md:w-lg">
            <form wire:submit="impor" class="space-y-4">
                <div>
                    <flux:heading size="lg">Impor Time Schedule</flux:heading>
                    <flux:subheading>Bobot {{ $tipe?->tipe }} akan diganti seluruhnya dengan isi sheet "TIME SCHEDULE". Bobot lama tetap tersimpan di riwayat.</flux:subheading>
                </div>
                <input type="file" wire:model="berkas" accept=".xlsx,.xls"
                       class="block w-full text-sm text-zinc-600 file:mr-3 file:rounded-md file:border-0 file:bg-zinc-900 file:px-3 file:py-1.5 file:text-sm file:font-semibold file:text-white hover:file:bg-zinc-700 dark:text-zinc-300 dark:file:bg-white dark:file:text-zinc-900" />
                <div wire:loading wire:target="berkas" class="text-xs text-zinc-500">Mengunggah…</div>
                <flux:error name="berkas" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="impor,berkas">Impor</flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- SALIN DARI TIPE LAIN --}}
        <flux:modal name="salin-bobot" class="w-full md:w-md">
            <form wire:submit="salin" class="space-y-4">
                <div>
                    <flux:heading size="lg">Salin bobot</flux:heading>
                    <flux:subheading>Bobot {{ $tipe?->tipe }} akan diganti dengan bobot tipe yang dipilih.</flux:subheading>
                </div>
                <flux:select wire:model="salinDari" placeholder="Pilih tipe sumber">
                    @foreach ($tipeList->where('id', '!=', $tipeId) as $t)
                        <flux:select.option value="{{ $t->id }}">{{ $t->tipe }}</flux:select.option>
                    @endforeach
                </flux:select>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Salin</flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- RIWAYAT VERSI --}}
        <flux:modal name="versi-bobot" class="w-full md:w-xl">
            <div class="space-y-4">
                <flux:heading size="lg">Riwayat bobot {{ $tipe?->tipe }}</flux:heading>
                @forelse ($versi as $v)
                    <div class="flex items-center justify-between gap-3 rounded-lg border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700">
                        <div>
                            <div class="font-semibold">{{ $v->label }}</div>
                            <div class="text-xs text-zinc-500">{{ $v->created_at->format('d/m/Y H:i') }} · {{ $v->user?->name ?? '—' }} · total {{ $this->angka((float) $v->total) }}%</div>
                        </div>
                        @if (! $loop->first)
                            <flux:button size="sm" wire:click="pulihkan({{ $v->id }})" wire:confirm="Pulihkan bobot ke versi ini?">Pulihkan</flux:button>
                        @else
                            <flux:badge size="sm" color="emerald">Dipakai</flux:badge>
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">Belum ada riwayat.</p>
                @endforelse
            </div>
        </flux:modal>

        {{-- LANGKAH PECAHAN --}}
        <flux:modal name="pecahan" class="w-full md:w-lg">
            <form wire:submit="simpanPecahan" class="space-y-4">
                <div>
                    <flux:heading size="lg">Langkah pengerjaan</flux:heading>
                    <flux:subheading>
                        {{ $pecahanGrup !== null ? ($grup[$pecahanGrup]['items'][$pecahanItem]['nama'] ?? '') : '' }} — persen kumulatif tiap langkah yang dicentang pengawas. Kosongkan untuk memakai tahap otomatis.
                    </flux:subheading>
                </div>
                @foreach ($pecahan as $i => $p)
                    <div class="flex items-start gap-2" wire:key="p-{{ $i }}">
                        <div class="w-24"><flux:input wire:model="pecahan.{{ $i }}.persen" type="number" min="1" max="100" placeholder="%" /></div>
                        <div class="flex-1"><flux:input wire:model="pecahan.{{ $i }}.nama" placeholder="Nama langkah, mis. Pembesian" /></div>
                        <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="hapusLangkah({{ $i }})" />
                    </div>
                @endforeach
                @error('pecahan.*.persen') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                @error('pecahan.*.nama') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                <flux:button size="sm" variant="ghost" icon="plus" wire:click="tambahLangkah">Tambah langkah</flux:button>
                <div class="flex justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Pakai</flux:button>
                </div>
            </form>
        </flux:modal>
    </div>
</section>
