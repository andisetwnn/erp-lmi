{{--
    Mode lihat saja (Advisor, 28 Des 2026): tombol yang menjalankan aksi pengubah data
    disembunyikan. Daftar memakai nama aksi persis (bukan awalan), jadi aksi baca —
    tab, saringan, urutan, riwayat, detail, unduh — tetap tampil.

    Ini lapisan tampilan saja. Penolakan sebenarnya ada di penjaga pusat
    (AppServiceProvider::jagaModeLihat), sehingga tombol yang terlewat pun tidak bisa
    mengubah data.
--}}
@php
    $aksiUbah = [
        // Umum
        'create', 'edit', 'save', 'delete', 'confirmDelete', 'toggleAktif',
        'simpan', 'hapus', 'buat', 'ubah', 'konfirmasiHapus',
        // Master
        'removeLogo', 'removeSiteplan', 'removeFotoKtp', 'createBulk', 'openPindahTipe', 'simpanPindahTipe',
        'pilihSemuaHalaman', 'bersihkanPilihan', 'openBulk', 'previewBulk', 'submitBulk',
        'createTempatKerja', 'editTempatKerja', 'saveTempatKerja', 'confirmDeleteTempatKerja',
        'openQuickAddTempatKerja', 'saveQuickTempatKerja', 'addKontakDarurat', 'removeKontakDarurat',
        'confirmDeleteCustomer', 'createSales', 'editSales', 'saveSales', 'confirmDeleteSales', 'toggleSalesAktif',
        'createJenis', 'editJenis', 'saveJenis', 'confirmDeleteJenis', 'createGrup', 'editGrup', 'saveGrup', 'confirmDeleteGrup',
        'addAjb', 'updateAjb', 'deleteAjb', 'openCopyModal', 'copyCoa',
        'openIdentitas', 'openJasa', 'openRekening', 'openDokumen', 'simpanIdentitas', 'simpanJasa', 'simpanRekening',
        'simpanDokumen', 'pakaiSaran', 'konfirmasiHapusDokumen', 'konfirmasiHapusRekening', 'konfirmasiHapusSubcon',
        'hapusDokumen', 'hapusRekening', 'hapusSubcon',
        // Promo & target
        'alihAktif', 'tambahTingkat', 'hapusTingkat', 'isiCepat', 'pilihSemuaTerlihat', 'isiSemuaAkad', 'isiSemuaPenjualan',
        // Keuangan & akunting
        'openKonfirmasi', 'submitKonfirmasi', 'openMateraiUpload', 'submitMateraiUpload',
        'openCreate', 'openEdit', 'openConfirm', 'executeConfirm', 'simpanDanPost', 'siapkanPostingMassal',
        'jalankanPostingMassal', 'tambahBaris', 'hapusBaris', 'openRekanan', 'kosongkanRekanan', 'togglePilihHalaman',
    ];
    $atribut = ['wire\\:click', 'wire\\:click\\.prevent', 'wire\\:click\\.stop'];
    $pemilih = [];
    foreach ($aksiUbah as $aksi) {
        foreach ($atribut as $a) {
            $pemilih[] = "[{$a}=\"{$aksi}\"]";
            $pemilih[] = "[{$a}^=\"{$aksi}(\"]";
        }
    }
    // Tautan ke halaman editor & unggahan berkas.
    $pemilih[] = 'a[href*="/siteplan-mapping"]';
    $pemilih[] = 'a[href$="/master/subcon/registrasi"]';
    $pemilih[] = 'input[type="file"]';
@endphp
<style>
    {!! implode(",\n    ", $pemilih) !!} { display: none !important; }
</style>
