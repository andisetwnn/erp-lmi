@php
    /**
     * Cetakan biaya tambahan unit — satu cetakan dua lembar, susunan sama dengan berkas
     * SPR Admin Sales:
     *  1. Surat Pernyataan (sheet "srt pernyataan kons"): konsumen (Pihak Pertama)
     *     menyerahkan pekerjaan kepada Pihak Kedua dan mentransfer biayanya ke sana.
     *  2. SPR Lembar Kedua (sheet "lb ke 2"): jadwal (termin) pembayaran, nominal dibagi
     *     rata 4 angsuran dengan tanggal yang sama dengan angsuran UM.
     *
     * Dipakai dua jalan: dicetak dari browser di detail SPR ERP, dan diunduh sebagai PDF
     * (DomPDF) dari DBOS ($untukPdf). Tata letaknya memakai tabel karena DomPDF tidak
     * mendukung grid/flex.
     */
    $untukPdf = $untukPdf ?? false;
    $prospect = $spr->prospectCustomer;
    $rumah = $spr->rumah;
    $proyek = $rumah?->proyek;
    $tipe = $rumah?->tipeRumah;

    $rp = fn ($v) => number_format((float) $v, 0, ',', '.');
    $luas = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
    $tipeTeks = $tipe && $tipe->luas_bangunan && $tipe->luas_tanah
        ? $luas($tipe->luas_bangunan).'/'.$luas($tipe->luas_tanah)
        : ($tipe?->nama_tipe ?? '—');

    $hp = function (?string $nomor): string {
        $angka = preg_replace('/\D/', '', (string) $nomor);
        $angka = preg_replace('/^62/', '0', $angka);

        return $angka === '' ? '—' : implode('-', array_filter([substr($angka, 0, 4), substr($angka, 4, 4), substr($angka, 8)]));
    };

    $alamat = array_values(array_filter([
        trim(($prospect?->alamat ?? '').' '.($prospect?->rt_rw ? 'RT/RW '.$prospect->rt_rw : '')),
        trim(($prospect?->kelurahan_nama ? 'KEL. '.$prospect->kelurahan_nama : '').' '.($prospect?->kecamatan_nama ? 'KEC. '.$prospect->kecamatan_nama : '')),
        $prospect?->kota_nama,
    ]));

    $uraian = $perusahaan?->uraian_biaya_tambahan ?: 'pekerjaan biaya tambahan';
    $pihakKedua = $perusahaan?->pihak_kedua_nama;
    $angsuran = $spr->jadwalBiayaTambahan();
    $kota = $proyek?->kota_kabupaten ?: 'Bogor';
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Biaya Tambahan {{ $rumah?->kode_unit }} — {{ $prospect?->nama_lengkap }}</title>
    <link rel="icon" href="/favicon.ico?v=2" sizes="any">
    <style>
        @page { size: A4 portrait; margin: 15mm 17mm; }
        * { box-sizing: border-box; }
        /* Margin kertas dari @page. Jangan beri margin pada html: DomPDF memasang margin
           @page lewat elemen html, jadi html { margin: 0 } membuat isi PDF mepet ke tepi. */
        body { margin: 0; padding: 0; color: #111; }
        body { font-family: Calibri, Carlito, Arial, Helvetica, sans-serif; font-size: 11.5pt; line-height: 1.4; }
        p { margin: 0; }
        table { border-collapse: collapse; }
        td, th { vertical-align: top; }
        .halaman-2 { page-break-before: always; break-before: page; }

        /* ── Lembar 1: Surat Pernyataan ── */
        .surat h1 { margin: 0 0 8mm; text-align: center; font-size: 15pt; font-weight: bold; text-decoration: underline; letter-spacing: .5px; }
        .surat .bagian { margin-top: 6mm; }
        .surat .isian { width: 100%; margin-top: 3mm; }
        .surat .isian td { padding: 1.2mm 0; }
        .surat .isian .label { width: 38mm; }
        .surat .isian .titik-dua { width: 5mm; }
        .surat .isian .nilai { font-weight: bold; text-transform: uppercase; }
        .surat .pernyataan { margin-top: 7mm; }
        .surat .tanggal { margin-top: 9mm; }
        .surat .ttd { width: 100%; margin-top: 5mm; }
        .surat .ttd > tr > td, .surat .ttd > tbody > tr > td { width: 50%; }
        .surat .judul-ttd { font-weight: bold; }
        .surat .materai { margin: 6mm 0 0 10mm; }
        .surat .materai td { width: 34mm; height: 22mm; border: 1.3px solid #222; text-align: center; vertical-align: middle; font-size: 10pt; color: #444; }
        .surat .ruang { height: 28mm; }
        .surat .garis-ttd { width: 62mm; border-top: 1px dashed #222; margin-top: 8mm; padding-top: 1mm; font-weight: bold; text-transform: uppercase; min-height: 6mm; }
        .surat .catatan { margin-top: 12mm; font-size: 10.5pt; }
        .surat .catatan .rek { font-weight: bold; }

        /* ── Lembar 2: SPR Lembar Kedua ── */
        .jadwal .lembar { font-weight: bold; font-size: 12.5pt; }
        .jadwal .bingkai { border: 1.4px solid #222; padding: 6mm 9mm 5mm; }
        .jadwal h1 { margin: 0 0 8mm; text-align: center; font-size: 14.5pt; font-weight: bold; }
        .jadwal .identitas { width: 82mm; }
        .jadwal .identitas td { border: 1.3px solid #222; padding: 2mm 4mm; font-weight: bold; }
        .jadwal .identitas .nama td { height: 13mm; }
        .jadwal .identitas span { text-transform: uppercase; }
        .jadwal .biaya { margin: 10mm 0 8mm; font-weight: bold; }
        .jadwal .biaya td { padding: 0; }
        .jadwal .biaya .label { width: 78mm; }
        .jadwal .termin { width: 100%; }
        .jadwal .termin th, .jadwal .termin td { border: 1.1px solid #222; padding: 2mm 3mm; font-size: 11pt; }
        .jadwal .termin th { background: #d9d9d9; font-weight: bold; text-align: center; }
        .jadwal .termin td { height: 8mm; }
        .jadwal .termin .angka { text-align: right; }
        .jadwal .termin .tengah { text-align: center; }
        .jadwal .termin .total td { font-weight: bold; border-bottom: 3px double #222; }
        .jadwal .tanggal { margin-top: 9mm; }
        .jadwal .ttd { width: 64%; margin-top: 1.5mm; }
        .jadwal .ttd td { width: 50%; border: 1.1px solid #222; padding: 1.5mm 2mm; }
        .jadwal .ttd .ruang { height: 30mm; vertical-align: bottom; font-weight: bold; text-transform: uppercase; font-size: 10pt; }
        .jadwal .rekening { margin-top: 6mm; font-style: italic; }

        @if (! $untukPdf)
            html { margin: 0; padding: 0; }
            html, body { background: #e5e5e5; }
            .print-toolbar { position: sticky; top: 0; z-index: 10; display: flex; justify-content: center; gap: 10px; padding: 10px; background: #fff; border-bottom: 1px solid #ddd; font-family: 'Segoe UI', Arial, sans-serif; }
            .print-toolbar .btn { border: 1px solid #d4d4d4; background: #fff; padding: 6px 16px; font-size: 13px; font-weight: 600; border-radius: 6px; cursor: pointer; color: #333; }
            .print-toolbar .btn-primary { background: #059669; color: #fff; border-color: #059669; }
            .kertas { width: 210mm; min-height: 297mm; margin: 14px auto; background: #fff; padding: 15mm 17mm; }
            @media print {
                html, body { background: #fff; }
                .print-toolbar { display: none !important; }
                .kertas { margin: 0; width: auto; min-height: 0; padding: 0; }
                * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            }
        @endif
    </style>
</head>
<body>
@unless ($untukPdf)
    <div class="print-toolbar">
        <button type="button" class="btn" onclick="window.close()">Tutup</button>
        <button type="button" class="btn btn-primary" onclick="window.print()">Cetak</button>
    </div>
@endunless

{{-- ===== LEMBAR 1: SURAT PERNYATAAN ===== --}}
<div class="kertas surat">
    <h1>SURAT PERNYATAAN</h1>

    <p>Yang bertanda tangan di bawah ini <b>Pihak Pertama</b>:</p>
    <table class="isian">
        <tr><td class="label">Nama Lengkap</td><td class="titik-dua">:</td><td class="nilai">{{ $prospect?->nama_lengkap ?? '—' }}</td></tr>
        <tr>
            <td class="label">Alamat Lengkap</td><td class="titik-dua">:</td>
            <td class="nilai">{!! $alamat ? collect($alamat)->map(fn ($b) => e($b))->implode('<br>') : '—' !!}</td>
        </tr>
        <tr><td class="label">Nomor Telp</td><td class="titik-dua">:</td><td class="nilai">{{ $hp($prospect?->hp) }}</td></tr>
    </table>

    <p class="bagian">Dengan ini memberikan tanggung jawab pekerjaan kepada <b>Pihak Kedua</b>:</p>
    <table class="isian">
        <tr><td class="label">Nama Badan</td><td class="titik-dua">:</td><td class="nilai">{{ $pihakKedua ?: '—' }}</td></tr>
        <tr><td class="label">Alamat Lengkap</td><td class="titik-dua">:</td><td class="nilai">{{ $perusahaan?->pihak_kedua_alamat ?: '—' }}</td></tr>
        <tr><td class="label">Nomor Telp</td><td class="titik-dua">:</td><td class="nilai">{{ $perusahaan?->pihak_kedua_telepon ?: '—' }}</td></tr>
    </table>

    <div class="pernyataan">
        <p>Saya menjamin kebenaran dan tanggung jawab atas pernyataan ini:</p>
        <p>Bahwa saya <b>Pihak Pertama</b>, benar membeli rumah dengan tipe {{ $tipeTeks }} di perumahan {{ $proyek?->nama_proyek ?? 'Grha Aryana' }}
            dan memerintahkan kepada <b>Pihak Kedua</b> untuk {{ $uraian }} Blok <b>{{ $rumah?->kode_unit }}</b>
            dengan biaya sebesar <b>Rp {{ $rp($rumah->biaya_tambahan) }},-</b></p>
    </div>

    <p class="bagian">Demikian Surat Pernyataan ini saya buat dengan sebenar-benarnya untuk digunakan sebagaimana mestinya.</p>

    <p class="tanggal">{{ $kota }}, ....................................</p>

    <table class="ttd">
        <tr>
            <td>
                <div class="judul-ttd">PIHAK PERTAMA,</div>
                <table class="materai"><tr><td>Materai</td></tr></table>
                <div class="garis-ttd">{{ $prospect?->nama_lengkap }}</div>
            </td>
            <td>
                <div class="judul-ttd">PIHAK KEDUA,</div>
                <div class="ruang"></div>
                <div class="garis-ttd"></div>
            </td>
        </tr>
    </table>

    @if ($perusahaan?->pihak_kedua_no_rekening)
        <div class="catatan">
            <div>Catatan:</div>
            <div>Biaya {{ $uraian }} ditransfer ke rekening {{ $perusahaan->pihak_kedua_bank }}</div>
            <div class="rek">a.n. {{ $pihakKedua }}, No. Rek: {{ $perusahaan->pihak_kedua_no_rekening }}</div>
        </div>
    @endif
</div>

{{-- ===== LEMBAR 2: SPR LEMBAR KEDUA ===== --}}
<div class="kertas jadwal halaman-2">
    <div class="lembar">SPR LEMBAR KEDUA</div>
    <div class="bingkai">
        <h1>JADWAL (TERMIN) PEMBAYARAN</h1>

        <table class="identitas">
            <tr><td>BLOK : <span>{{ $rumah?->kode_unit }}</span></td></tr>
            <tr class="nama"><td>NAMA : <span>{{ $prospect?->nama_lengkap }}</span></td></tr>
        </table>

        <table class="biaya">
            <tr>
                <td class="label">Biaya {{ $uraian }}</td>
                <td>: Rp {{ $rp($rumah->biaya_tambahan) }},-</td>
            </tr>
        </table>

        <table class="termin">
            <thead>
                <tr>
                    <th style="width: 34%">TGL</th>
                    <th style="width: 33%">PEMBAYARAN KE</th>
                    <th>NOMINAL Rp</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($angsuran as $a)
                    <tr>
                        <td class="tengah">{{ $a['tanggal']?->format('d/m/Y') }}</td>
                        <td class="tengah">ANGSURAN {{ $a['urutan'] }}</td>
                        <td class="angka">{{ $rp($a['jumlah']) }}</td>
                    </tr>
                @endforeach
                <tr class="total">
                    <td class="tengah">TOTAL</td>
                    <td></td>
                    <td class="angka">{{ $rp(array_sum(array_column($angsuran, 'jumlah'))) }}</td>
                </tr>
            </tbody>
        </table>

        <div class="tanggal">{{ strtoupper($kota) }}, ......................................</div>
        <table class="ttd">
            <tr><td>KONSUMEN</td><td>MARKETING</td></tr>
            <tr><td class="ruang">{{ $prospect?->nama_lengkap }}</td><td class="ruang">{{ $spr->sales?->nama }}</td></tr>
        </table>

        @if ($perusahaan?->pihak_kedua_no_rekening)
            <div class="rekening">Tfr ke rek. a.n. {{ $pihakKedua }}, {{ $perusahaan->pihak_kedua_bank }}, No. Rek: {{ $perusahaan->pihak_kedua_no_rekening }}</div>
        @endif
    </div>
</div>
</body>
</html>
