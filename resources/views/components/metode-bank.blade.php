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
--}}

@php
    $pilihanBank = \App\Support\BankPengirim::pilihan();
@endphp

<div class="grid gap-3 sm:grid-cols-2">
    <flux:field>
        <flux:label>{{ __('Metode Pembayaran') }}</flux:label>
        @if ($lama)
            <flux:select wire:model.live="{{ $metode }}">
                <flux:select.option value="transfer">{{ __('Bank Transfer') }}</flux:select.option>
                <flux:select.option value="{{ $lama }}">{{ \App\Support\BankPengirim::LABEL_METODE[$lama] ?? ucfirst($lama) }} ({{ __('data lama') }})</flux:select.option>
            </flux:select>
        @else
            <div class="flex h-10 items-center gap-2 rounded-lg border border-zinc-200 bg-zinc-50 px-3 text-sm font-semibold text-zinc-800 dark:border-zinc-700 dark:bg-zinc-800/60 dark:text-zinc-200">
                <flux:icon.building-library class="size-4 text-zinc-500" />
                {{ __('Bank Transfer') }}
            </div>
        @endif
        <flux:error :name="$metode" />
    </flux:field>

    @if ($nilai === 'transfer')
        <flux:field>
            <flux:label>{{ __('Dari Bank') }} <span class="ms-1 text-red-500">*</span></flux:label>
            <flux:select wire:model="{{ $bank }}" :placeholder="__('Pilih bank pengirim')">
                @foreach ($pilihanBank as $b)
                    <flux:select.option value="{{ $b->id }}">{{ $b->nama }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error :name="$bank" />
        </flux:field>
    @endif
</div>
