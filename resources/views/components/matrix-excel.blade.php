@props([
    'lembar',       // MatrixSistemExport::lembar() — susunan yang sama dengan berkas unduhan
    'sheet',        // nama sheet aktif (MIKRO, MAKRO, NON LOT, SUDAH AKAD)
])

{{--
    Tampilan Excel Laporan Matrix (22 Des 2026): data yang sama dengan tabel, disusun
    persis seperti lembar di berkas unduhan — label tahap, judul kolom dua baris,
    kolom A–B dibekukan. Tab sheet di bawah sama dengan tab laporan.
--}}

@php
    $kolom = $lembar['kolom'];
    $barisAkhir = max(array_keys($lembar['baris']) ?: [1]) + 3;
    // Satuan lebar kolom Excel ≈ satu huruf; dalam piksel kira-kira 7 × lebar + 5.
    $px = fn (string $h) => (int) (($lembar['lebar'][$h] ?? 9) * 7 + 5);
    $lebarTabel = 44 + array_sum(array_map($px, $kolom));
    $kiri = [];
    $x = 44;
    foreach (array_slice($kolom, 0, $lembar['beku']) as $h) {
        $kiri[$h] = $x;
        $x += $px($h);
    }
    $tampil = fn (mixed $nilai, string $jenis): string => match ($jenis) {
        'uang' => number_format((float) $nilai, 0, ',', '.'),
        'tanggal' => $nilai->format('d/m/Y'),
        'persen' => round((float) $nilai * 100).'%',
        default => (string) $nilai,
    };
@endphp

<div class="mx-buku" x-data="{
        alamat: 'A1',
        isi: '',
        pilih(e) {
            const td = e.target.closest('td[data-k]');
            if (! td) return;
            this.$root.querySelector('.mx-dipilih')?.classList.remove('mx-dipilih');
            td.classList.add('mx-dipilih');
            this.alamat = td.dataset.k;
            this.isi = td.textContent.trim();
        },
    }">
    <style>
        .mx-buku { --mx-garis: #e1e1e1; --mx-kepala: #f3f3f3; --mx-hijau: #217346;
                   border: 1px solid #d4d4d8; border-radius: .5rem; overflow: hidden; background: #fff; color: #1f1f1f;
                   font-family: Calibri, Carlito, 'Segoe UI', system-ui, sans-serif; font-size: 12.5px; }
        .mx-rumus { display: flex; align-items: center; height: 30px; border-bottom: 1px solid #d4d4d8; background: #fff; font-size: 12px; }
        .mx-alamat { width: 76px; padding: 0 8px; border-right: 1px solid #d4d4d8; font-weight: 600; color: #333; }
        .mx-fx { padding: 0 10px; border-right: 1px solid #e4e4e7; font-style: italic; font-family: Georgia, serif; color: #888; }
        .mx-isi { min-width: 0; flex: 1; padding: 0 8px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
        .mx-gulir { max-height: 72vh; overflow: auto; overscroll-behavior: contain; }
        .mx-tabel { table-layout: fixed; border-collapse: separate; border-spacing: 0; }
        .mx-tabel th, .mx-tabel td { height: 21px; padding: 0 4px; border-right: 1px solid var(--mx-garis); border-bottom: 1px solid var(--mx-garis);
                                     white-space: nowrap; overflow: hidden; text-overflow: clip; vertical-align: middle; }
        .mx-tabel thead th { position: sticky; top: 0; z-index: 3; background: var(--mx-kepala); color: #555; font-weight: 400; text-align: center;
                             border-bottom-color: #c8c8c8; }
        .mx-tabel .mx-nomor { position: sticky; left: 0; z-index: 2; width: 44px; background: var(--mx-kepala); color: #555; font-weight: 400;
                              text-align: center; border-right-color: #c8c8c8; }
        .mx-tabel thead .mx-pojok { left: 0; z-index: 5; }
        .mx-tabel td { background: #fff; cursor: cell; }

        /* Isi sel menurut jenisnya — seperti format angka di berkas. */
        .mx-uang, .mx-angka, .mx-persen { text-align: right; font-variant-numeric: tabular-nums; }
        .mx-tanggal { text-align: right; font-variant-numeric: tabular-nums; }
        .mx-judul { font-size: 15px; font-weight: 700; overflow: visible !important; }
        .mx-tahap { font-weight: 700; overflow: visible !important; }
        .mx-teks-luap { overflow: visible !important; z-index: 2; }
        .mx-tabel td.mx-kepala { background: #f2f2f2; font-weight: 700; text-align: center; white-space: normal; line-height: 1.15;
                                 padding: 3px 4px; border-right-color: #8c8c8c; border-bottom-color: #8c8c8c; font-size: 11.5px; }
        .mx-tabel tr.mx-baris-kepala td:first-of-type { border-left: 1px solid #8c8c8c; }
        .mx-tabel tr.mx-baris-kepala-atas td.mx-kepala { border-top: 1px solid #8c8c8c; }
        .mx-tabel td.mx-dipilih { outline: 2px solid var(--mx-hijau); outline-offset: -2px; }

        /* Kolom A–B dibekukan, seperti berkas Matrix (layar lebar saja). */
        @media (min-width: 768px) {
            .mx-tabel .mx-beku { position: sticky; z-index: 1; }
            .mx-tabel thead .mx-beku { z-index: 4; }
            .mx-tabel .mx-beku-akhir { box-shadow: 2px 0 0 #c8c8c8; }
            /* Judul di kolom A meluber melewati kolom B yang juga dibekukan. */
            .mx-tabel .mx-beku.mx-teks-luap { z-index: 2; }
        }

        .mx-sheet-bilah { display: flex; align-items: stretch; gap: 2px; padding: 0 8px; border-top: 1px solid #d4d4d8; background: #f3f3f3;
                          overflow-x: auto; }
        .mx-sheet { padding: 6px 14px; font-size: 12px; color: #444; white-space: nowrap; border-bottom: 3px solid transparent; }
        .mx-sheet:hover { background: #e9e9e9; }
        .mx-sheet.mx-aktif { background: #fff; color: var(--mx-hijau); font-weight: 700; border-bottom-color: var(--mx-hijau); }
        .mx-sheet:focus-visible { outline: 2px solid var(--mx-hijau); outline-offset: -2px; }
    </style>

    <div class="mx-rumus" aria-hidden="true">
        <span class="mx-alamat" x-text="alamat"></span>
        <span class="mx-fx">fx</span>
        <span class="mx-isi" x-text="isi"></span>
    </div>

    <div class="mx-gulir">
        <table class="mx-tabel" style="width: {{ $lebarTabel }}px" @click="pilih($event)">
            <colgroup>
                <col style="width: 44px">
                @foreach ($kolom as $h)
                    <col style="width: {{ $px($h) }}px">
                @endforeach
            </colgroup>
            <thead>
                <tr>
                    <th class="mx-nomor mx-pojok"></th>
                    @foreach ($kolom as $h)
                        <th @class(['mx-beku' => isset($kiri[$h]), 'mx-beku-akhir' => $h === array_key_last($kiri)])
                            @isset($kiri[$h]) style="left: {{ $kiri[$h] }}px" @endisset>{{ $h }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @for ($r = 1; $r <= $barisAkhir; $r++)
                    @php
                        $sel = $lembar['baris'][$r] ?? [];
                        $kepala = $sel !== [] && head($sel)[1] === 'kepala';
                        $kepalaAtas = $kepala && ! (($lembar['baris'][$r - 1] ?? []) && head($lembar['baris'][$r - 1])[1] === 'kepala');
                        // Baris judul di atas sheet dan label tahap: teksnya boleh meluber ke sel kosong di kanannya.
                        $luap = $sel !== [] && ! $kepala && ! isset($sel['C']);
                    @endphp
                    <tr @class(['mx-baris-kepala' => $kepala, 'mx-baris-kepala-atas' => $kepalaAtas])>
                        <th class="mx-nomor">{{ $r }}</th>
                        @foreach ($kolom as $h)
                            @php
                                [$nilai, $jenis] = $sel[$h] ?? ['', 'kosong'];
                                $teks = $nilai === '' ? '' : $tampil($nilai, $jenis);
                            @endphp
                            <td data-k="{{ $h.$r }}"
                                @class([
                                    'mx-'.$jenis,
                                    'mx-teks-luap' => $luap && $teks !== '',
                                    'mx-beku' => isset($kiri[$h]),
                                    'mx-beku-akhir' => $h === array_key_last($kiri),
                                ])
                                @isset($kiri[$h]) style="left: {{ $kiri[$h] }}px" @endisset>{{ $teks }}</td>
                        @endforeach
                    </tr>
                @endfor
            </tbody>
        </table>
    </div>

    <div class="mx-sheet-bilah" role="tablist" aria-label="{{ __('Sheet') }}">
        @foreach (\App\Exports\MatrixSistemExport::SHEET as $nama => [$tabSheet])
            <button type="button" role="tab" wire:click="pilihTab('{{ $tabSheet }}')"
                    aria-selected="{{ $nama === $sheet ? 'true' : 'false' }}"
                    @class(['mx-sheet', 'mx-aktif' => $nama === $sheet])>{{ $nama }}</button>
        @endforeach
    </div>
</div>
