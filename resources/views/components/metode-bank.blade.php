@props([
    'metode',              // nama properti Livewire untuk metode, mis. "trxMetode"
    'bank',                // nama properti Livewire untuk bank pengirim, mis. "trxBankId"
    'nilai' => 'transfer', // metode saat ini
    'lama' => null,        // metode data lama yang masih dipertahankan saat koreksi ('tunai' / 'cash')
])

{{--
    Metode pembayaran + bank pengirim konsumen (24 Des 2026). Di lapangan semua lewat
    transfer, jadi pilihan Cash dinonaktifkan dulu; data lama yang tercatat tunai/cash
    tetap bisa dipertahankan saat dikoreksi.

    Bank yang paling sering dipakai jadi tombol (sekali ketuk di HP); sisanya ada di
    "Lainnya" yang bisa dicari dan dikelompokkan.
--}}

@php
    $pemilih = \App\Support\BankPengirim::untukPemilih();
    $labelLama = \App\Support\BankPengirim::LABEL_METODE[$lama] ?? ucfirst((string) $lama);
@endphp

<div class="space-y-3">
    @if ($lama)
        <flux:field>
            <flux:label>{{ __('Metode Pembayaran') }}</flux:label>
            <div class="grid grid-cols-2 gap-1 rounded-lg bg-zinc-100 p-1 dark:bg-zinc-800">
                @foreach (['transfer' => __('Bank Transfer'), $lama => $labelLama.' ('.__('data lama').')'] as $kunci => $teks)
                    <button type="button" wire:click="$set('{{ $metode }}', '{{ $kunci }}')"
                            aria-pressed="{{ $nilai === $kunci ? 'true' : 'false' }}"
                            @class([
                                'rounded-md px-3 py-1.5 text-sm font-medium transition',
                                'bg-white text-zinc-900 shadow-sm dark:bg-zinc-700 dark:text-white' => $nilai === $kunci,
                                'text-zinc-500 hover:text-zinc-800 dark:text-zinc-400 dark:hover:text-zinc-200' => $nilai !== $kunci,
                            ])>
                        {{ $teks }}
                    </button>
                @endforeach
            </div>
            <flux:error :name="$metode" />
        </flux:field>
    @endif

    @if ($nilai === 'transfer')
        <div x-data="{
                prop: @js($bank),
                semua: @js($pemilih['semua']),
                populer: @js(array_column($pemilih['populer'], 'id')),
                lainnya: false,
                cari: '',
                get nilai() { const v = this.$wire.get(this.prop); return v === null || v === undefined ? '' : String(v); },
                get dipilih() { return this.semua.find((b) => b.id === this.nilai); },
                get diLuarPopuler() { return this.nilai !== '' && ! this.populer.includes(this.nilai); },
                get kelompok() {
                    const s = this.cari.trim().toLowerCase();
                    {{-- Dicocokkan dari awal kata: "go" → GoPay, bukan Jago. --}}
                    const cocok = this.semua.filter((b) => {
                        const teks = (b.pendek + ' ' + b.lengkap).toLowerCase();
                        return ! s || teks.split(/[^a-z0-9]+/).some((kata) => kata.startsWith(s)) || (s.includes(' ') && teks.includes(s));
                    });
                    return ['Bank', 'Bank Digital', 'Dompet Digital']
                        .map((nama) => ({ nama, isi: cocok.filter((b) => b.kelompok === nama) }))
                        .filter((k) => k.isi.length);
                },
                bukaLainnya() {
                    this.lainnya = ! this.lainnya;
                    this.cari = '';
                    if (this.lainnya && window.matchMedia('(min-width: 640px)').matches) {
                        this.$nextTick(() => this.$refs.cari.focus());
                    }
                },
                pilih(id) { this.$wire.set(this.prop, id, false); this.lainnya = false; this.cari = ''; },
                pilihPertama() { const k = this.kelompok[0]; if (k) { this.pilih(k.isi[0].id); } },
            }">
            <div class="mb-2 flex items-center justify-between gap-2">
                <flux:label>{{ __('Dari Bank') }} <span class="ms-1 text-red-500">*</span></flux:label>
                @unless ($lama)
                    <span class="inline-flex items-center gap-1 text-xs text-zinc-500 dark:text-zinc-400">
                        <flux:icon.building-library variant="micro" />
                        {{ __('Bank Transfer') }}
                    </span>
                @endunless
            </div>

            <div class="grid grid-cols-4 gap-2" role="group" aria-label="{{ __('Bank pengirim') }}">
                @foreach ($pemilih['populer'] as $b)
                    <button type="button" @click="pilih(@js($b['id']))"
                            :aria-pressed="nilai === @js($b['id'])"
                            :class="nilai === @js($b['id'])
                                ? 'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900'
                                : 'border-zinc-200 bg-white text-zinc-700 hover:border-zinc-400 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:border-zinc-500'"
                            class="h-10 truncate rounded-lg border px-1 text-sm font-semibold transition">
                        {{ $b['pendek'] }}
                    </button>
                @endforeach

                <button type="button" @click="bukaLainnya()" :aria-expanded="lainnya"
                        :class="diLuarPopuler
                            ? 'border-zinc-900 bg-zinc-900 text-white dark:border-white dark:bg-white dark:text-zinc-900'
                            : (lainnya
                                ? 'border-zinc-400 bg-zinc-50 text-zinc-800 dark:border-zinc-500 dark:bg-zinc-700 dark:text-zinc-100'
                                : 'border-dashed border-zinc-300 bg-white text-zinc-600 hover:border-zinc-400 dark:border-zinc-600 dark:bg-zinc-800 dark:text-zinc-300')"
                        class="h-10 min-w-0 truncate rounded-lg border px-1 text-sm font-semibold transition"
                        x-text="diLuarPopuler ? dipilih?.pendek : @js(__('Lainnya'))">
                </button>
            </div>

            <div x-show="lainnya" x-cloak x-transition.opacity.duration.100ms
                 class="mt-2 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                <div class="flex items-center gap-2 border-b border-zinc-200 bg-zinc-50 px-3 dark:border-zinc-700 dark:bg-zinc-800/60">
                    <flux:icon.magnifying-glass variant="micro" class="text-zinc-400" />
                    <input x-ref="cari" x-model="cari" type="text" autocomplete="off"
                           @keydown.enter.prevent="pilihPertama()"
                           @keydown.escape.stop.prevent="lainnya = false"
                           placeholder="{{ __('Cari bank atau dompet digital…') }}"
                           class="h-10 w-full border-0 bg-transparent text-sm text-zinc-800 placeholder:text-zinc-400 focus:outline-none focus:ring-0 dark:text-zinc-100" />
                </div>
                <div class="max-h-60 overflow-y-auto py-1">
                    <template x-for="k in kelompok" :key="k.nama">
                        <div>
                            <div class="px-3 pb-1 pt-2 text-[11px] font-semibold uppercase tracking-wide text-zinc-400" x-text="k.nama"></div>
                            <template x-for="b in k.isi" :key="b.id">
                                <button type="button" @click="pilih(b.id)"
                                        :class="nilai === b.id ? 'bg-zinc-100 dark:bg-zinc-700' : 'hover:bg-zinc-50 dark:hover:bg-zinc-800'"
                                        class="flex w-full items-center gap-3 px-3 py-2 text-left">
                                    <span class="w-24 shrink-0 truncate text-sm font-semibold text-zinc-800 dark:text-zinc-100" x-text="b.pendek"></span>
                                    <span class="min-w-0 flex-1 truncate text-xs text-zinc-500 dark:text-zinc-400" x-text="b.lengkap"></span>
                                    <flux:icon.check variant="micro" class="shrink-0 text-zinc-900 dark:text-white" x-show="nilai === b.id" />
                                </button>
                            </template>
                        </div>
                    </template>
                    <p x-show="kelompok.length === 0" class="px-3 py-4 text-center text-sm text-zinc-500">
                        {{ __('Bank tidak ditemukan. Tambahkan dulu di Master Data › Bank.') }}
                    </p>
                </div>
            </div>

            <flux:error :name="$bank" class="mt-2" />
        </div>
    @endif
</div>
