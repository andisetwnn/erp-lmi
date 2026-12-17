{{--
    Penggeser kanan-kiri bersama yang menempel di dasar layar (16 Des 2026), untuk semua
    tabel lebar: bila sebuah tabel sedang terlihat tetapi penggeser bawaannya masih di
    bawah layar, penggeser ini muncul selebar tabel itu dan menggesernya — tidak perlu
    turun ke baris terakhir dulu. Begitu dasar tabel terlihat, penggeser bawaan dipakai lagi.

    Satu elemen di <body>, di luar komponen Livewire, supaya tidak tersapu saat halaman
    diperbarui; tabelnya dicari ulang tiap kali halaman bergulir atau berubah. Hanya mulai
    layar md — di HP tabel digeser dengan usapan.
--}}
<style>
    #gulir-tempel { position: fixed; bottom: 0; z-index: 40; display: none; height: 16px; overflow-x: scroll; overflow-y: hidden; border-radius: 9999px; background-color: rgb(244 244 245 / 0.95); box-shadow: 0 -1px 3px rgb(0 0 0 / 0.08); scrollbar-color: rgb(161 161 170) transparent; }
    #gulir-tempel::-webkit-scrollbar { height: 14px; }
    #gulir-tempel::-webkit-scrollbar-track { background: transparent; }
    #gulir-tempel::-webkit-scrollbar-thumb { background-color: rgb(161 161 170); border-radius: 9999px; border: 3px solid transparent; background-clip: content-box; }
    #gulir-tempel::-webkit-scrollbar-thumb:hover { background-color: rgb(113 113 122); }
    .dark #gulir-tempel { background-color: rgb(39 39 42 / 0.95); }
</style>
<script data-navigate-once>
    (() => {
        if (window.gulirTempel) {
            return;
        }
        window.gulirTempel = true;

        const layarLebar = window.matchMedia('(min-width: 768px)');
        let penggeser = null;
        let isi = null;
        let aktif = null;
        let dariPenggeser = false;
        let dijadwalkan = false;

        const siapkan = () => {
            if (!penggeser) {
                penggeser = document.createElement('div');
                penggeser.id = 'gulir-tempel';
                penggeser.setAttribute('aria-hidden', 'true');
                isi = document.createElement('div');
                isi.style.height = '1px';
                penggeser.appendChild(isi);
                penggeser.addEventListener('scroll', () => {
                    if (aktif) {
                        dariPenggeser = true;
                        aktif.scrollLeft = penggeser.scrollLeft;
                    }
                }, { passive: true });
            }
            if (!document.body.contains(penggeser)) {
                document.body.appendChild(penggeser);
            }
        };

        // Tabel yang lebih lebar dari kotaknya (bukan selisih beberapa piksel), bukan di dalam dialog.
        const calon = () => [...document.querySelectorAll('.overflow-x-auto, .overflow-auto, .overflow-x-scroll')]
            .filter((el) => el.querySelector('table') && !el.closest('dialog') && el.scrollWidth > el.clientWidth + 16 && el.getClientRects().length);

        const perbarui = () => {
            dijadwalkan = false;
            siapkan();
            const tinggi = window.innerHeight;
            aktif = layarLebar.matches
                ? (calon().find((el) => {
                    const r = el.getBoundingClientRect();

                    return r.top < tinggi - 60 && r.bottom > tinggi;
                }) ?? null)
                : null;

            if (!aktif) {
                penggeser.style.display = 'none';

                return;
            }

            const r = aktif.getBoundingClientRect();
            penggeser.style.display = 'block';
            penggeser.style.left = r.left + 'px';
            penggeser.style.width = r.width + 'px';
            // Jangkauan geser dibuat sama persis dengan tabelnya.
            isi.style.width = (aktif.scrollWidth - aktif.clientWidth + penggeser.clientWidth) + 'px';

            if (dariPenggeser) {
                dariPenggeser = false;
            } else if (Math.abs(penggeser.scrollLeft - aktif.scrollLeft) > 1) {
                penggeser.scrollLeft = aktif.scrollLeft;
            }
        };

        const jadwalkan = () => {
            if (!dijadwalkan) {
                dijadwalkan = true;
                requestAnimationFrame(perbarui);
            }
        };

        document.addEventListener('scroll', jadwalkan, { passive: true, capture: true });
        window.addEventListener('resize', jadwalkan);
        document.addEventListener('livewire:navigated', jadwalkan);
        new MutationObserver(jadwalkan).observe(document.documentElement, { childList: true, subtree: true });
        jadwalkan();
    })();
</script>
