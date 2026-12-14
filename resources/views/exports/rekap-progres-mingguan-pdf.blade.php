<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Rekap Progress Mingguan</title>
    <style>
        @page { margin: 10mm 12mm 12mm 12mm; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; color: #111; }
        .kop { margin-bottom: 8px; }
        .kop table { width: 100%; border-collapse: collapse; }
        .kop td { vertical-align: middle; padding: 0; }
        .kop td.logo-col { width: 55px; padding-right: 8px; }
        .kop td.logo-col img { width: 48px; height: auto; }
        .kop .company { font-size: 12px; font-weight: bold; text-transform: uppercase; }
        .kop .title { font-size: 11px; font-weight: bold; margin-top: 2px; }
        .periode-info { float: right; font-size: 9px; padding: 3px 8px; border: 1px solid #d4b400; background: #fff2cc; color: #7a5c00; font-weight: bold; }

        table.rekap { width: 100%; border-collapse: collapse; margin-top: 4px; }
        table.rekap th, table.rekap td { border: 1px solid #999; padding: 3px 4px; }
        table.rekap th { background: #c6e0b4; font-size: 7.5px; text-transform: uppercase; text-align: center; }
        table.rekap td.angka { text-align: right; font-family: DejaVu Sans Mono, monospace; white-space: nowrap; }
        table.rekap td.tengah { text-align: center; }
        tr.bagian td { background: #ddebf7; font-weight: bold; font-style: italic; }
        .merah { color: #b00020; font-weight: bold; }
        .selesai { background: #f4cccc; color: #990000; font-weight: bold; text-align: center; }

        table.ringkas { margin-top: 8px; border-collapse: collapse; }
        table.ringkas td { padding: 2px 10px 2px 0; font-size: 8.5px; }
        table.ttd { width: 100%; margin-top: 18px; border-collapse: collapse; }
        table.ttd td { text-align: center; vertical-align: top; font-size: 8.5px; width: 25%; }
        .ruang-ttd { height: 42px; }
        .catatan { margin-top: 6px; font-size: 7px; color: #777; }
    </style>
</head>
<body>
@php
    $logoPath = public_path('images/logo.png');
    $logoData = is_file($logoPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath)) : null;
    $persen = fn ($v) => $v === null ? '–' : number_format((float) $v, 2, ',', '.').'%';
    $r = $ringkasan;
@endphp
<div class="kop">
    <table>
        <tr>
            @if ($logoData)
                <td class="logo-col"><img src="{{ $logoData }}" alt="Logo" /></td>
            @endif
            <td>
                <div class="company">{{ $perusahaan?->nama ?? 'PT LANGIT MEMBANGUN INDONESIA' }}</div>
                <div class="title">REKAP PROGRESS MINGGUAN · PROYEK PERUMAHAN {{ strtoupper($proyek?->nama_proyek ?? '') }}</div>
            </td>
            <td style="text-align:right; width:30%;">
                <span class="periode-info">Per: {{ $unggahan->tanggal_progres->translatedFormat('d F Y') }}</span>
            </td>
        </tr>
    </table>
</div>

<table class="rekap">
    <thead>
        <tr>
            <th rowspan="2" style="width:3%">No</th>
            <th rowspan="2" style="width:9%">Sub-cont</th>
            <th rowspan="2" style="width:4%">Lot</th>
            <th rowspan="2" style="width:14%">SPK/ADD</th>
            <th rowspan="2" style="width:4%">Vol</th>
            <th rowspan="2" style="width:4%">Sat</th>
            <th rowspan="2">Type Blok</th>
            <th colspan="2">Progres</th>
            <th rowspan="2" style="width:7%">Kenaikan Progress (%)</th>
            <th rowspan="2" style="width:7%">Rencana Progress (%)</th>
            <th rowspan="2" style="width:6%">Deviasi (%)</th>
            <th rowspan="2" style="width:7%">Ket</th>
        </tr>
        <tr>
            <th style="width:7%">Minggu lalu</th>
            <th style="width:7%">Minggu sekarang</th>
        </tr>
    </thead>
    <tbody>
        <tr class="bagian"><td colspan="13">PEMBANGUNAN RUMAH</td></tr>
        @foreach ($baris as $i => $b)
            <tr>
                <td class="tengah">{{ $i + 1 }}</td>
                <td>{{ $b['subcon'] }}</td>
                <td class="tengah">{{ $b['lot'] }}</td>
                <td>{{ $b['nomor'] }}</td>
                <td class="tengah">{{ $b['vol'] }}</td>
                <td class="tengah">UNIT</td>
                <td>{{ $b['teks'] }}</td>
                <td class="angka">{{ $persen($b['progres_lalu']) }}</td>
                <td class="angka">{{ $persen($b['progres']) }}</td>
                <td class="angka">{{ $persen($b['kenaikan']) }}</td>
                <td class="angka">{{ $persen($b['rencana']) }}</td>
                <td class="angka {{ $b['deviasi'] !== null && $b['deviasi'] <= -5 ? 'merah' : '' }}">{{ $persen($b['deviasi']) }}</td>
                <td class="{{ $b['keterangan'] === 'Selesai' ? 'selesai' : 'tengah' }}">{{ $b['keterangan'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<table class="ringkas">
    <tr><td>Rumah dalam SPK</td><td><b>{{ number_format($r['rumah'], 0, ',', '.') }} unit</b></td></tr>
    <tr><td>Jumlah SPK</td><td><b>{{ $r['spk'] }} SPK</b></td></tr>
    <tr><td>Rata-rata kenaikan progres</td><td><b>{{ $persen($r['rata_kenaikan']) }}</b></td></tr>
    <tr><td>Pembangunan rata-rata per minggu</td><td><b>{{ $r['per_minggu'] === null ? '–' : number_format($r['per_minggu'], 2, ',', '.').' unit' }}</b></td></tr>
</table>

<table class="ttd">
    <tr>
        <td>Menyetujui,</td>
        <td colspan="2">Dibuat oleh,</td>
        <td>{{ $unggahan->tanggal_progres->translatedFormat('d F Y') }}</td>
    </tr>
    <tr><td class="ruang-ttd"></td><td></td><td></td><td></td></tr>
    <tr>
        <td>Project Manager</td>
        <td>Pengawas Lapangan</td>
        <td>Pengawas Lapangan</td>
        <td>Admin Teknik</td>
    </tr>
</table>

<div class="catatan">
    Progres minggu sekarang = rata-rata progres unit dalam SPK (unggahan per {{ $unggahan->tanggal_progres->translatedFormat('d F Y') }}).
    Minggu lalu = {{ $sebelumnya ? 'unggahan per '.$sebelumnya->tanggal_progres->translatedFormat('d F Y') : 'kolom minggu lalu di REKAP berkas yang sama' }}.
    Dicetak {{ now()->translatedFormat('d F Y H:i') }}.
</div>
</body>
</html>
