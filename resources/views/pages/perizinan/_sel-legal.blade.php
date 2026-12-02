{{-- Satu sel tampilan Data Legal. Dipakai dari data-sertifikat dengan $k (kolom) dan $tambahan (kelas sel). --}}
@php
    $jenisSel = $isianInfo[$k][1];
    $nilai = $s?->getAttribute($k);
@endphp
<td @class(['px-3 py-2', $tambahan])>
    @if ($jenisSel === 'tanggal')
        <span @class(['whitespace-nowrap tabular-nums', 'text-zinc-400' => ! $nilai])>{{ $tglPendek($nilai) ?? '—' }}</span>
    @elseif ($k === 'luas_sertifikat')
        {{-- Luas tanah diambil dari master tipe rumah; luas di sertifikat hanya muncul kalau berbeda. --}}
        @if ($luasTanah > 0)
            <span @class(['font-mono tabular-nums', 'font-semibold text-violet-700 dark:text-violet-400' => $luasBeda])>{{ $luasTeks($luasTanah) }}</span>
            @if ($luasBeda)
                <span class="block whitespace-nowrap font-mono text-[10px] tabular-nums text-violet-700 dark:text-violet-400" title="Luas di sertifikat beda dengan master">
                    sert. {{ $luasTeks($nilai) }}{{ $s->luas_sertifikat_2 !== null ? ' + '.$luasTeks($s->luas_sertifikat_2) : '' }}
                </span>
            @endif
        @elseif ($nilai !== null)
            <span class="font-mono tabular-nums">{{ $luasTeks($nilai) }}</span>
        @else
            <span class="text-zinc-400">—</span>
        @endif
    @elseif (in_array($k, ['pbg_nomor', 'ajb_nomor'], true))
        {{-- Tanggalnya di bawah nomor, supaya tabel tidak melebar. --}}
        @php $tanggalIkut = $s?->getAttribute($k === 'pbg_nomor' ? 'pbg_tanggal' : 'ajb_tanggal'); @endphp
        <span @class(['block whitespace-nowrap font-mono', 'text-zinc-400' => blank($nilai)])>{{ $nilai ?: '—' }}</span>
        @if ($tanggalIkut)
            <span class="block text-[10px] tabular-nums text-zinc-500">{{ $tglPendek($tanggalIkut) }}</span>
        @endif
    @else
        <span @class(['whitespace-nowrap font-mono', 'text-zinc-400' => blank($nilai)])>{{ $nilai ?: '—' }}</span>
        @if ($k === 'nib' && filled($s?->nib_2))
            <span class="block max-w-44 truncate font-mono text-[10px] text-zinc-500" title="NIB bidang kedua: {{ $s->nib_2 }}">bid. 2: {{ $s->nib_2 }}</span>
        @endif
    @endif
</td>
