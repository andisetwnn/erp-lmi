@props([
    'lembar',   // MatrixSistemExport::lembar() — isinya sama dengan berkas unduhan
])

{{--
    Tampilan Per Tahap Laporan Matrix (22 Des 2026): dikelompokkan per tahap dengan
    judul kolom berkelompok seperti lembar Matrix (Uang Muka, Admin KPR, Kode Bank,
    Legal, Teknik), tapi digambar sebagai kartu ERP, bukan tiruan Excel. Kolom yang
    kosong untuk semua unit di tampilan ini disembunyikan; Blok dan No jadi satu.
--}}

@php
    [$atas, $bawah] = $lembar['kepala'];

    // Singkatan tetap huruf besar; kata lain jadi huruf awal besar ("TOTAL HARGA JUAL" → "Total Harga Jual").
    $singkatan = ['UM', 'KPR', 'SBUM', 'AJB', 'BBA', 'BM', 'WCR', 'SP3K', 'LPA', 'KO', 'FL', 'TA', 'IMB', 'SLF', 'HGB',
        'SA', 'JA', 'KW', 'SB', 'KTP', 'LB', 'LT', 'LOT'];
    $label = fn (string $t) => collect(explode(' ', $t))
        ->map(fn ($k) => in_array($k, $singkatan, true) ? ($k === 'LOT' ? 'Lot' : $k) : ucfirst(mb_strtolower($k)))
        ->implode(' ');

    // Kolom yang punya isi di salah satu unit.
    $berisi = collect($lembar['blok'])->flatMap(fn ($b) => collect($b['baris'])->flatMap(fn ($sel) => array_keys($sel)))->unique()->flip();

    // Kelompok kolom dari judul dua baris: judul atas memulai kelompok, kolom berikutnya
    // yang judul atasnya kosong ikut kelompok itu dengan judul bawahnya.
    $grup = [];
    foreach ($lembar['kolom'] as $h) {
        if (in_array($h, ['A', 'B', 'C', 'D'], true)) {
            continue;
        }
        $t = $atas[$h] ?? '';
        if ($t !== '' || $grup === []) {
            $grup[] = ['judul' => $label($t), 'kolom' => []];
        }
        if (isset($berisi[$h])) {
            $grup[array_key_last($grup)]['kolom'][$h] = $label($bawah[$h] ?? '');
        }
    }
    $grup = array_values(array_filter($grup, fn ($g) => $g['kolom'] !== []));
    $bertingkat = collect($grup)->contains(fn ($g) => count($g['kolom']) > 1 || head($g['kolom']) !== '');

    $nilai = fn (array $sel, string $h): string => match (true) {
        ! isset($sel[$h]) => '—',
        $sel[$h][1] === 'uang' => (float) $sel[$h][0] == 0.0 ? '—' : number_format((float) $sel[$h][0], 0, ',', '.'),
        $sel[$h][1] === 'tanggal' => $sel[$h][0]->format('d/m/y'),
        $sel[$h][1] === 'persen' => round((float) $sel[$h][0] * 100).'%',
        default => (string) $sel[$h][0],
    };
    $kanan = fn (array $sel, string $h) => in_array($sel[$h][1] ?? '', ['uang', 'persen', 'angka'], true);

    $warnaSeksi = [
        'SUDAH AKAD' => 'purple', 'TERBIT SP3K' => 'green', 'CASH' => 'green', 'PROSES BANK' => 'blue',
        'BERKAS BELUM LENGKAP' => 'amber', 'BL BELUM WAWANCARA' => 'amber', 'STOK' => 'zinc',
    ];

    $th = 'whitespace-nowrap px-2 py-2 text-left text-[10px] font-bold uppercase tracking-wider text-zinc-500';
    $td = 'whitespace-nowrap px-2 py-1.5';
    $bekuTh = 'md:sticky z-20 bg-zinc-50 dark:bg-zinc-800';
    $bekuTd = 'md:sticky z-10 bg-white dark:bg-zinc-900';
    $kiriNo = 'left:0; width:2.75rem; min-width:2.75rem; max-width:2.75rem;';
    $kiriNama = 'left:2.75rem; width:13rem; min-width:13rem; max-width:13rem;';
    $kiriUnit = 'left:15.75rem; min-width:4.5rem; box-shadow: inset -1px 0 0 rgb(161 161 170 / 0.4);';
@endphp

<div class="space-y-4">
    @forelse ($lembar['blok'] as $blok)
        <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900" wire:key="tahap-{{ $blok['seksi'] }}">
            <div class="flex items-center gap-2 border-b border-zinc-100 px-4 py-3 dark:border-zinc-800">
                <flux:badge size="sm" :color="$warnaSeksi[$blok['seksi']] ?? 'zinc'">{{ $blok['seksi'] }}</flux:badge>
                <span class="text-xs text-zinc-500"><b class="font-semibold text-zinc-800 dark:text-zinc-200">{{ count($blok['baris']) }}</b> {{ __('unit') }}</span>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead class="bg-zinc-50 dark:bg-zinc-800">
                        <tr>
                            <th class="{{ $th }} {{ $bekuTh }} text-right" style="{{ $kiriNo }}" @if ($bertingkat) rowspan="2" @endif>{{ __('No') }}</th>
                            <th class="{{ $th }} {{ $bekuTh }}" style="{{ $kiriNama }}" @if ($bertingkat) rowspan="2" @endif>{{ $label($atas['B'] ?? 'NAMA') }}</th>
                            <th class="{{ $th }} {{ $bekuTh }}" style="{{ $kiriUnit }}" @if ($bertingkat) rowspan="2" @endif>{{ __('Unit') }}</th>
                            @foreach ($grup as $g)
                                @if (count($g['kolom']) === 1 && head($g['kolom']) === '')
                                    <th class="{{ $th }}" @if ($bertingkat) rowspan="2" @endif>{{ $g['judul'] }}</th>
                                @else
                                    <th class="{{ $th }} border-b border-l border-zinc-200 text-center dark:border-zinc-700" colspan="{{ count($g['kolom']) }}">{{ $g['judul'] }}</th>
                                @endif
                            @endforeach
                        </tr>
                        @if ($bertingkat)
                            <tr>
                                @foreach ($grup as $g)
                                    @unless (count($g['kolom']) === 1 && head($g['kolom']) === '')
                                        @foreach ($g['kolom'] as $sub)
                                            <th @class([$th, 'border-l border-zinc-200 dark:border-zinc-700' => $loop->first])>{{ $sub ?: $g['judul'] }}</th>
                                        @endforeach
                                    @endunless
                                @endforeach
                            </tr>
                        @endif
                    </thead>
                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($blok['baris'] as $sel)
                            <tr class="hover:bg-zinc-50 dark:hover:bg-zinc-800/50">
                                <td class="{{ $td }} {{ $bekuTd }} text-right font-mono tabular-nums text-zinc-400" style="{{ $kiriNo }}">{{ $sel['A'][0] ?? '' }}</td>
                                <td class="{{ $td }} {{ $bekuTd }} truncate font-medium text-zinc-900 dark:text-white" style="{{ $kiriNama }}" title="{{ $sel['B'][0] ?? '' }}">{{ $sel['B'][0] ?? '—' }}</td>
                                <td class="{{ $td }} {{ $bekuTd }} font-mono font-semibold" style="{{ $kiriUnit }}">
                                    {{ ($sel['C'][0] ?? '').(isset($sel['D']) ? '-'.str_pad((string) $sel['D'][0], 2, '0', STR_PAD_LEFT) : '') }}
                                </td>
                                @foreach ($grup as $g)
                                    @foreach ($g['kolom'] as $h => $sub)
                                        <td @class([
                                            $td,
                                            'text-right font-mono tabular-nums' => $kanan($sel, $h),
                                            'font-mono tabular-nums' => ($sel[$h][1] ?? '') === 'tanggal',
                                            'max-w-56 truncate' => ($sel[$h][1] ?? '') === 'teks',
                                            'border-l border-zinc-100 dark:border-zinc-800' => $loop->first && count($g['kolom']) > 1,
                                        ]) @if (($sel[$h][1] ?? '') === 'teks') title="{{ $sel[$h][0] }}" @endif>{{ $nilai($sel, $h) }}</td>
                                    @endforeach
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @empty
        <div class="rounded-2xl border border-zinc-200 bg-white px-4 py-12 text-center text-sm italic text-zinc-400 dark:border-zinc-700 dark:bg-zinc-900">
            {{ __('Tidak ada unit yang cocok dengan filter.') }}
        </div>
    @endforelse
</div>
