<?php

use App\Models\Master\Proyek;
use App\Models\Master\Rumah;
use App\Models\Master\Subcon;
use App\Models\Teknik\Spk;
use App\Models\Teknik\SpkUnit;
use App\Services\SpkService;
use App\Support\ProyekAktif;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Permintaan SPK (alur DDM): Admin Teknik menyusun unit per LOT dengan harga borongan,
 * lalu menyimpan sebagai draft atau langsung mengajukannya untuk disetujui.
 */
new #[Title('Permintaan SPK')] class extends Component {
    public ?int $spkId = null;

    public ?int $proyekId = null;

    public string $judul = '';

    public ?int $subconId = null;

    public string $tanggalMulai = '';

    public string $durasiMinggu = '';

    public string $catatan = '';

    /** @var array<int, array{lot: string, harga: string}> rumah_id => isian */
    public array $units = [];

    public string $lotBaru = 'LOT 1';

    public string $cariUnit = '';

    /** @var array<string, mixed> */
    public array $ketentuan = [];

    /** @var list<string> */
    public array $masalah = [];

    public function mount(?int $id = null): void
    {
        if ($id) {
            $spk = Spk::with('units.lot')->findOrFail($id);
            abort_unless($spk->bisaDiubah(), 403);

            $this->spkId = $spk->id;
            $this->proyekId = $spk->proyek_id;
            $this->judul = $spk->judul;
            $this->subconId = $spk->subcon_id;
            $this->tanggalMulai = $spk->tanggal_mulai?->toDateString() ?? '';
            $this->durasiMinggu = (string) ($spk->durasi_minggu ?? '');
            $this->catatan = (string) $spk->catatan;
            $this->ketentuan = $spk->ketentuanLengkap();

            foreach ($spk->units as $u) {
                $this->units[$u->rumah_id] = ['lot' => $u->lot?->nama ?? 'LOT 1', 'harga' => self::rupiah((float) $u->harga_borongan)];
            }

            $this->lotBaru = $spk->units->first()?->lot?->nama ?? 'LOT 1';
        } else {
            $this->proyekId = ProyekAktif::sinkron(null);
            $this->ketentuan = Spk::KETENTUAN_BAWAAN;
        }
    }

    private static function rupiah(float $n): string
    {
        return $n > 0 ? number_format($n, 0, ',', '.') : '';
    }

    private static function angka(string $teks): float
    {
        return (float) str_replace(['.', ' ', 'Rp'], '', $teks);
    }

    public function pilihUnit(int $rumahId): void
    {
        if (isset($this->units[$rumahId])) {
            unset($this->units[$rumahId]);

            return;
        }

        $rumah = Rumah::with('tipeRumah')->where('proyek_id', $this->proyekId)->find($rumahId);

        if ($rumah && ! isset($this->dipegang()[$rumahId])) {
            $this->units[$rumahId] = ['lot' => trim($this->lotBaru) ?: 'LOT 1', 'harga' => self::rupiah((float) $rumah->tipeRumah?->harga_borongan)];
        }
    }

    public function pilihBlok(string $blok): void
    {
        $tersedia = Rumah::with('tipeRumah')->where('proyek_id', $this->proyekId)->where('blok', $blok)->get()
            ->reject(fn (Rumah $r) => isset($this->dipegang()[$r->id]));
        $semuaTerpilih = $tersedia->every(fn (Rumah $r) => isset($this->units[$r->id]));

        foreach ($tersedia as $r) {
            if ($semuaTerpilih) {
                unset($this->units[$r->id]);
            } elseif (! isset($this->units[$r->id])) {
                $this->units[$r->id] = ['lot' => trim($this->lotBaru) ?: 'LOT 1', 'harga' => self::rupiah((float) $r->tipeRumah?->harga_borongan)];
            }
        }
    }

    public function tambahTermin(): void
    {
        $this->ketentuan['termin'][] = ['bayar' => '', 'progres' => ''];
    }

    public function hapusTermin(int $i): void
    {
        unset($this->ketentuan['termin'][$i]);
        $this->ketentuan['termin'] = array_values($this->ketentuan['termin']);
    }

    /** @return array<int, string> rumah_id => label SPK lain yang sedang memegangnya */
    private function dipegang(): array
    {
        return SpkUnit::with('spk:id,nomor,status')
            ->whereHas('spk', fn ($q) => $q->where('proyek_id', $this->proyekId)
                ->whereIn('status', Spk::STATUS_MEMEGANG_UNIT)
                ->when($this->spkId, fn ($qq) => $qq->whereKeyNot($this->spkId)))
            ->get()
            ->mapWithKeys(fn (SpkUnit $u) => [$u->rumah_id => $u->spk->label()])
            ->all();
    }

    public function simpan(bool $ajukan = false): void
    {
        $layanan = app(SpkService::class);
        abort_unless(Auth::user()?->can('teknik.spk.kelola'), 403);

        $this->validate([
            'judul' => ['required', 'string', 'max:200'],
            'subconId' => ['nullable', 'integer', 'exists:subcon,id'],
            'tanggalMulai' => ['nullable', 'date'],
            'durasiMinggu' => ['nullable', 'integer', 'min:1', 'max:104'],
            'catatan' => ['nullable', 'string', 'max:2000'],
            'units.*.lot' => ['nullable', 'string', 'max:100'],
            'ketentuan.termin.*.bayar' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'ketentuan.termin.*.progres' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], [], ['judul' => 'judul pekerjaan', 'durasiMinggu' => 'durasi', 'tanggalMulai' => 'tanggal mulai']);

        $spk = $this->spkId ? Spk::findOrFail($this->spkId) : null;
        $proyek = Proyek::findOrFail($this->proyekId);

        $isianUnit = collect($this->units)->map(fn ($u, $rumahId) => [
            'rumah_id' => (int) $rumahId,
            'lot' => $u['lot'] ?? null,
            'harga_borongan' => self::angka((string) ($u['harga'] ?? '')),
        ])->values()->all();

        $ketentuan = $this->ketentuan;
        $ketentuan['termin'] = collect($ketentuan['termin'] ?? [])
            ->filter(fn ($t) => filled($t['bayar'] ?? null))
            ->map(fn ($t) => ['bayar' => (float) $t['bayar'], 'progres' => (float) ($t['progres'] ?? 0)])
            ->values()->all();

        $spk = $layanan->simpan($spk, $proyek, [
            'judul' => $this->judul,
            'subcon_id' => $this->subconId,
            'tanggal_mulai' => $this->tanggalMulai ?: null,
            'durasi_minggu' => $this->durasiMinggu !== '' ? (int) $this->durasiMinggu : null,
            'catatan' => $this->catatan,
            'ketentuan' => $ketentuan,
        ], $isianUnit, Auth::id());

        $this->spkId = $spk->id;

        if ($ajukan) {
            try {
                $layanan->ajukan($spk, Auth::id());
            } catch (ValidationException $e) {
                $this->masalah = $e->errors()['spk'] ?? [];
                Flux::toast(variant: 'warning', text: 'Draft tersimpan, tapi belum bisa diajukan — lihat catatan di atas.');

                return;
            }

            Flux::toast(variant: 'success', text: 'Permintaan SPK diajukan untuk disetujui.');
        } else {
            Flux::toast(variant: 'success', text: 'Draft SPK tersimpan.');
        }

        $this->redirectRoute('teknik.spk.show', $spk->id, navigate: true);
    }

    public function with(): array
    {
        $rumah = $this->proyekId
            ? Rumah::with('tipeRumah:id,tipe,harga_borongan')->where('proyek_id', $this->proyekId)
                ->orderBy('blok')->orderByRaw('LENGTH(nomor_unit)')->orderBy('nomor_unit')->get()
            : collect();

        $cari = mb_strtoupper(trim($this->cariUnit));
        $tampil = $cari === '' ? $rumah : $rumah->filter(fn (Rumah $r) => str_contains(mb_strtoupper($r->kode_unit.' '.$r->tipeRumah?->tipe), $cari));

        $terpilih = $rumah->whereIn('id', array_keys($this->units))->values();
        $nilai = collect($this->units)->sum(fn ($u) => self::angka((string) ($u['harga'] ?? '')));

        $target = null;
        if ($this->tanggalMulai !== '' && (int) $this->durasiMinggu > 0) {
            $target = CarbonImmutable::parse($this->tanggalMulai)->addWeeks((int) $this->durasiMinggu)->subDay();
        }

        return [
            'perBlok' => $tampil->groupBy('blok'),
            'terpilih' => $terpilih,
            'dipegang' => $this->dipegang(),
            'nilai' => $nilai,
            'target' => $target,
            'subconList' => Subcon::where('is_aktif', true)->orderBy('nama')->get(['id', 'nama']),
        ];
    }
}; ?>

<section class="w-full">
    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="mb-6 flex items-start gap-3">
            <a href="{{ $spkId ? route('teknik.spk.show', $spkId) : route('teknik.spk.index') }}" wire:navigate
               class="mt-1 inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-zinc-200 bg-white text-zinc-600 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">
                <flux:icon.arrow-left class="size-4" />
            </a>
            <div>
                <flux:heading size="xl">{{ $spkId ? 'Ubah permintaan SPK' : 'Permintaan SPK baru' }}</flux:heading>
                <flux:subheading>Susun unit per LOT dan harga borongannya. Setelah diajukan, SPK terbit begitu disetujui.</flux:subheading>
            </div>
        </div>

        @if ($masalah)
            <div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                <p class="mb-1 font-semibold">Belum bisa diajukan:</p>
                <ul class="list-disc space-y-0.5 pl-5">
                    @foreach ($masalah as $m) <li>{{ $m }}</li> @endforeach
                </ul>
            </div>
        @endif

        <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_22rem]">
            <div class="space-y-4">
                {{-- INFO --}}
                <div class="space-y-3 rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                    <flux:input wire:model="judul" label="Judul pekerjaan" placeholder="mis. Pembangunan rumah LOT 3 blok AA" />
                    <div class="grid gap-3 sm:grid-cols-3">
                        <flux:select wire:model="subconId" label="Subcon">
                            <flux:select.option value="">Pilih subcon</flux:select.option>
                            @foreach ($subconList as $s)
                                <flux:select.option value="{{ $s->id }}">{{ $s->nama }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input type="date" wire:model.live="tanggalMulai" label="Tanggal mulai" />
                        <flux:input type="number" min="1" wire:model.live.debounce.400ms="durasiMinggu" label="Durasi (minggu)" />
                    </div>
                    @if ($target)
                        <p class="text-xs text-zinc-500">Target selesai: <b>{{ $target->locale('id')->translatedFormat('d F Y') }}</b></p>
                    @endif
                    <flux:textarea wire:model="catatan" label="Catatan (opsional)" rows="2" />
                </div>

                {{-- PILIH UNIT --}}
                <div class="rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="mb-3 grid gap-2 sm:grid-cols-[1fr_12rem] sm:items-end">
                        <flux:input wire:model.live.debounce.300ms="cariUnit" icon="magnifying-glass" placeholder="Cari unit atau tipe…" size="sm" />
                        <flux:input wire:model="lotBaru" size="sm" label="LOT untuk unit yang dipilih" />
                    </div>
                    <div class="max-h-96 space-y-3 overflow-y-auto pr-1">
                        @forelse ($perBlok as $blok => $daftarRumah)
                            <div wire:key="blok-{{ $blok }}">
                                <button type="button" wire:click="pilihBlok('{{ $blok }}')" class="mb-1.5 text-xs font-bold text-zinc-600 underline-offset-2 hover:underline dark:text-zinc-300">Blok {{ $blok }}</button>
                                <div class="flex flex-wrap gap-1.5">
                                    @foreach ($daftarRumah as $r)
                                        @php $dipilih = isset($units[$r->id]); $pegang = $dipegang[$r->id] ?? null; @endphp
                                        <button type="button" wire:key="r-{{ $r->id }}" @if (! $pegang) wire:click="pilihUnit({{ $r->id }})" @endif
                                                title="{{ $pegang ? 'Sudah di '.$pegang : $r->tipeRumah?->tipe }}"
                                                @class([
                                                    'rounded-md border px-2 py-1 font-mono text-xs transition',
                                                    'border-orange-500 bg-orange-500 text-white' => $dipilih,
                                                    'border-zinc-200 bg-white hover:border-zinc-400 dark:border-zinc-700 dark:bg-zinc-900' => ! $dipilih && ! $pegang,
                                                    'cursor-not-allowed border-zinc-100 bg-zinc-100 text-zinc-400 line-through dark:border-zinc-800 dark:bg-zinc-800' => $pegang,
                                                ])>{{ $r->kode_unit }}</button>
                                    @endforeach
                                </div>
                            </div>
                        @empty
                            <p class="text-sm text-zinc-500">Tidak ada unit.</p>
                        @endforelse
                    </div>
                    <p class="mt-2 text-[11px] text-zinc-500">Klik nama blok untuk memilih seluruh unitnya. Unit bercoret sudah ada di SPK lain.</p>
                </div>

                {{-- UNIT TERPILIH --}}
                <div class="overflow-hidden rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="border-b border-zinc-100 px-4 py-2.5 text-sm font-semibold dark:border-zinc-800">Unit dalam SPK ({{ $terpilih->count() }})</div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead class="bg-zinc-50 text-left text-[10px] font-semibold uppercase text-zinc-500 dark:bg-zinc-800">
                                <tr>
                                    <th class="px-4 py-2">Unit</th>
                                    <th class="px-4 py-2">Tipe</th>
                                    <th class="px-4 py-2">LOT</th>
                                    <th class="px-4 py-2 text-right">Harga borongan (Rp)</th>
                                    <th class="w-10"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                @forelse ($terpilih as $r)
                                    <tr wire:key="t-{{ $r->id }}">
                                        <td class="whitespace-nowrap px-4 py-2 font-mono font-semibold">{{ $r->kode_unit }}</td>
                                        <td class="px-4 py-2 text-zinc-600 dark:text-zinc-400">{{ $r->tipeRumah?->tipe ?? '—' }}</td>
                                        <td class="px-4 py-2"><input wire:model.blur="units.{{ $r->id }}.lot" class="w-24 rounded border border-zinc-200 bg-white px-2 py-1 text-xs dark:border-zinc-700 dark:bg-zinc-900" /></td>
                                        <td class="px-4 py-2 text-right"><input wire:model.blur="units.{{ $r->id }}.harga" inputmode="numeric" placeholder="0" class="w-36 rounded border border-zinc-200 bg-white px-2 py-1 text-right font-mono text-xs dark:border-zinc-700 dark:bg-zinc-900" /></td>
                                        <td class="px-2 py-2"><button type="button" wire:click="pilihUnit({{ $r->id }})" class="rounded p-1 text-zinc-400 hover:text-rose-600"><flux:icon.x-mark class="size-4" /></button></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="px-4 py-8 text-center text-sm text-zinc-500">Belum ada unit dipilih.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            {{-- SAMPING: NILAI + KETENTUAN + AKSI --}}
            <div class="space-y-4">
                <div class="rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="text-[10px] font-bold uppercase text-zinc-500">Nilai kontrak</div>
                    <div class="mt-1 font-mono text-2xl font-bold tabular-nums">Rp {{ number_format($nilai, 0, ',', '.') }}</div>
                    <div class="text-xs text-zinc-500">{{ count($units) }} unit</div>
                    <div class="mt-4 flex flex-col gap-2">
                        <flux:button variant="primary" wire:click="simpan(true)" wire:loading.attr="disabled">Simpan &amp; ajukan</flux:button>
                        <flux:button wire:click="simpan(false)" wire:loading.attr="disabled">Simpan draft</flux:button>
                    </div>
                </div>

                <div class="space-y-3 rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                    <div>
                        <div class="text-sm font-semibold">Ketentuan</div>
                        <div class="text-[11px] text-zinc-500">Untuk isi pasal di cetakan SPK.</div>
                    </div>
                    <div>
                        <div class="mb-1 grid grid-cols-[1fr_1fr_auto] gap-2 text-[10px] font-semibold uppercase text-zinc-500"><span>Bayar %</span><span>Saat progres %</span><span></span></div>
                        @foreach ($ketentuan['termin'] ?? [] as $i => $t)
                            <div class="mb-1.5 grid grid-cols-[1fr_1fr_auto] gap-2" wire:key="termin-{{ $i }}">
                                <flux:input size="sm" type="number" wire:model="ketentuan.termin.{{ $i }}.bayar" />
                                <flux:input size="sm" type="number" wire:model="ketentuan.termin.{{ $i }}.progres" />
                                <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="hapusTermin({{ $i }})" />
                            </div>
                        @endforeach
                        <flux:button size="xs" variant="ghost" icon="plus" wire:click="tambahTermin">Termin</flux:button>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <flux:input size="sm" type="number" wire:model="ketentuan.retensi" label="Retensi %" />
                        <flux:input size="sm" type="number" wire:model="ketentuan.masa_pemeliharaan" label="Pemeliharaan (hari)" />
                        <flux:input size="sm" type="number" wire:model="ketentuan.denda_permil" label="Denda ‰/hari" />
                        <flux:input size="sm" type="number" wire:model="ketentuan.pph" label="PPh %" />
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
