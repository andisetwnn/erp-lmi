<?php

use App\Models\Master\Proyek;
use App\Services\SiteplanService;
use App\Support\ProyekAktif;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Siteplan penjualan (17 Des 2026) — permintaan atasan: melihat kavling mana yang
 * sudah terjual dan mana yang belum, langsung di gambar siteplan. Baca saja; letak
 * kavling diatur di Master Proyek › Mapping Siteplan.
 */
new #[Title('Siteplan')] class extends Component
{
    #[Url(as: 'proyek')]
    public ?int $proyekId = null;

    public function mount(): void
    {
        $this->proyekId = ProyekAktif::sinkron($this->proyekId);
    }

    #[On('active-proyek-changed')]
    public function syncProyek(int $proyekId): void
    {
        $this->proyekId = $proyekId;
    }

    public function with(): array
    {
        $proyek = $this->proyekId ? Proyek::find($this->proyekId) : null;
        $layanan = app(SiteplanService::class);
        $ukuran = $proyek ? $layanan->ukuranGambar($proyek) : null;
        $unit = collect($ukuran ? $layanan->unit($proyek->id, ...$ukuran) : []);
        $dipetakan = $unit->whereNotNull('titik');
        $bolehLihatSpr = auth()->user()->can('spr.lihat');

        return [
            'proyek' => $proyek,
            'ukuran' => $ukuran,
            'unit' => $dipetakan,
            'jumlah' => $unit->countBy('kategori'),
            'total' => $unit->count(),
            'belumDipetakan' => $unit->whereNull('titik')->pluck('kode'),
            // Bingkai awal: kotak yang memuat semua kavling, supaya peta dibuka pas di
            // kawasannya dan bukan di sudut kosong gambar (mata angin, skala).
            'bingkai' => SiteplanService::kotak($dipetakan),
            // Tiap blok: kotaknya untuk diperbesar saat diketuk, dan ringkasan isinya.
            'blok' => $unit->groupBy('blok')
                ->map(fn ($isi) => [
                    'kotak' => SiteplanService::kotak($isi->whereNotNull('titik')),
                    'jumlah' => $isi->countBy('kategori')->all(),
                    'total' => $isi->count(),
                ])
                ->filter(fn ($b) => $b['kotak'] !== null),
            // LOT pembangunan (kolom LOT rumah, sama dengan Laporan Matrix) untuk menyaring
            // peta; 'non' = unit yang belum masuk LOT, diletakkan paling akhir.
            'daftarLot' => $unit->groupBy(fn ($u) => $u['lot'] ?? 'non')
                ->sortKeysUsing(fn ($a, $b) => [$a === 'non', $a] <=> [$b === 'non', $b])
                ->map(fn ($isi) => [
                    'kotak' => SiteplanService::kotak($isi->whereNotNull('titik')),
                    'jumlah' => $isi->countBy('kategori')->all(),
                    'total' => $isi->count(),
                ]),
            'rincian' => $dipetakan->mapWithKeys(fn ($u) => [$u['id'] => [
                'kode' => $u['kode'],
                'blok' => $u['blok'],
                'nomor' => $u['nomor'],
                'kategori' => $u['kategori'],
                'label' => SiteplanService::KATEGORI[$u['kategori']],
                'tahap' => $u['tahap'],
                'konsumen' => $u['konsumen'],
                'sales' => $u['sales'],
                'tanggal_spr' => $u['tanggal_spr'],
                'tanggal_akad' => $u['tanggal_akad'],
                'bayar' => $u['bayar'],
                'harga' => $u['harga'] > 0 ? 'Rp '.number_format($u['harga'], 0, ',', '.') : null,
                'tipe' => $u['tipe'],
                'progres' => $u['progres'],
                'progres_angka' => $u['progres_angka'],
                'lot' => $u['lot'],
                'spr_url' => $bolehLihatSpr && $u['spr_id'] ? route('marketing.spr.show', $u['spr_id']) : null,
                'x' => $u['label_x'],
                'y' => $u['label_y'],
                'sisi' => $u['sisi'],
            ]]),
        ];
    }
}; ?>

<section class="w-full">
    <style>
        .sp { --sp-tersedia: #facc15; --sp-tersedia-teks: #422006; --sp-terjual: #60a5fa; --sp-terjual-teks: #0b1f45;
              --sp-akad: #1e3a8a; --sp-akad-teks: #ffffff; --sp-draft: #e4e4e7; --sp-draft-garis: #a1a1aa; --sp-draft-teks: #52525b;
              --sp-pilih: #e11d48; }

        /* Kartu jumlah — ringkas di HP supaya peta cepat terlihat. */
        .sp-kartu { padding: .75rem; }
        .sp-angka { font-size: 1.5rem; line-height: 2rem; }
        @media (min-width: 640px) { .sp-kartu { padding: 1rem; } .sp-angka { font-size: 1.875rem; line-height: 2.25rem; } }

        /* Peta */
        .sp-peta { position: relative; height: 60vh; min-height: 360px; overflow: hidden; touch-action: none; background: #fff; }
        @media (min-width: 768px) { .sp-peta { height: 74vh; } }
        .sp-peta.sp-penuh { position: fixed; inset: 0; z-index: 70; height: auto; min-height: 0; border: 0; border-radius: 0; }
        .sp-scene { position: absolute; left: 0; top: 0; transform-origin: 0 0; }
        .sp-scene svg { display: block; width: 100%; height: 100%; user-select: none; -webkit-user-select: none; }
        .sp-u polygon { stroke: #fff; stroke-width: 3; cursor: pointer; transition: opacity .15s; }
        .sp-u text { font-family: 'IBM Plex Mono', ui-monospace, monospace; font-weight: 700; text-anchor: middle; dominant-baseline: central; pointer-events: none; }
        .sp-tersedia polygon { fill: var(--sp-tersedia); } .sp-tersedia text { fill: var(--sp-tersedia-teks); }
        .sp-terjual polygon { fill: var(--sp-terjual); } .sp-terjual text { fill: var(--sp-terjual-teks); }
        .sp-akad polygon { fill: var(--sp-akad); } .sp-akad text { fill: var(--sp-akad-teks); }
        .sp-draft polygon { fill: url(#sp-arsir); } .sp-draft text { fill: var(--sp-draft-teks); }
        .sp-u:hover polygon { filter: brightness(1.08); }
        .sp-u.sp-dipilih polygon { stroke: var(--sp-pilih); stroke-width: 3px; vector-effect: non-scaling-stroke; }
        [data-sorot="tersedia"] .sp-u:not(.sp-tersedia), [data-sorot="terjual"] .sp-u:not(.sp-terjual),
        [data-sorot="akad"] .sp-u:not(.sp-akad), [data-sorot="draft"] .sp-u:not(.sp-draft) { opacity: .12; }
        .sp-blok { fill: transparent; cursor: zoom-in; }
        .sp-blok:hover { fill: rgb(124 58 237 / .05); }
        .sp-blok.sp-blok-aktif { fill: rgb(124 58 237 / .07); stroke: #7c3aed; stroke-width: 2px; stroke-dasharray: 6 4; vector-effect: non-scaling-stroke; }

        /* Lapisan di atas peta */
        .sp-alat { position: absolute; right: .75rem; top: .75rem; z-index: 20; display: flex; flex-direction: column; gap: .375rem; }
        .sp-legenda { position: absolute; left: .75rem; top: .75rem; z-index: 20; display: flex; flex-wrap: wrap; gap: .375rem; max-width: calc(100% - 4.5rem); }
        .sp-rinci { position: absolute; left: .75rem; right: .75rem; bottom: .75rem; z-index: 20; padding: .875rem 1rem;
                    max-height: 55%; overflow-y: auto; overscroll-behavior: contain; }
        @media (min-width: 640px) { .sp-rinci { right: auto; width: 20rem; padding: 1rem; max-height: calc(100% - 1.5rem); } }
        .sp-penuh .sp-alat, .sp-penuh .sp-legenda { top: calc(.75rem + env(safe-area-inset-top)); }
        .sp-penuh .sp-rinci { bottom: calc(.75rem + env(safe-area-inset-bottom)); }
        .sp-tip { position: absolute; z-index: 25; pointer-events: none; display: flex; gap: .4rem; white-space: nowrap;
                  transform: translate(-50%, calc(-100% - 14px)); padding: .3rem .55rem; border-radius: .45rem;
                  background: #18181b; color: #fff; font-size: 12px; box-shadow: 0 4px 12px rgb(0 0 0 / .2); }
        .sp-pesan { position: absolute; inset: 0; z-index: 15; display: flex; align-items: center; justify-content: center; padding: 1rem;
                    background: rgb(24 24 27 / .45); color: #fff; font-size: .95rem; font-weight: 600; text-align: center; pointer-events: none; }

        .sp-cicip { display: inline-block; width: 1.1rem; height: .8rem; border-radius: 3px; flex-shrink: 0; }
        .sp-cicip-draft { background: repeating-linear-gradient(45deg, var(--sp-draft) 0 3px, var(--sp-draft-garis) 3px 5px); }
        .sp-dl { display: grid; grid-template-columns: auto 1fr; gap: .3rem .9rem; }
        .sp-bar { height: 6px; margin-top: .35rem; border-radius: 999px; background: #e4e4e7; overflow: hidden; }
        .sp-bar > i { display: block; height: 100%; border-radius: inherit; background: #10b981; }
        .dark .sp-bar { background: #3f3f46; }
        /* Saring per LOT */
        .sp-lot { display: flex; flex-wrap: wrap; align-items: center; gap: .3rem; }
        .sp-lot-judul { margin-right: .2rem; font-size: 10px; font-weight: 700; letter-spacing: .14em; color: #71717a; }
        .sp-lot-pil { min-width: 2.125rem; height: 2.125rem; padding: 0 .65rem; border: 1px solid #e4e4e7; border-radius: 999px;
                      background: #fff; color: #3f3f46; font-size: .8125rem; font-weight: 600; font-variant-numeric: tabular-nums;
                      transition: background-color .15s, border-color .15s, color .15s; }
        .sp-lot-pil:hover { border-color: #c4b5fd; }
        .sp-lot-pil:focus-visible { outline: 2px solid #a78bfa; outline-offset: 2px; }
        .sp-lot-pil.sp-lot-aktif { border-color: #7c3aed; background: #7c3aed; color: #fff; }
        .dark .sp-lot-pil { border-color: #3f3f46; background: #18181b; color: #d4d4d8; }
        .dark .sp-lot-pil:hover { border-color: #7c3aed; }
        .dark .sp-lot-pil.sp-lot-aktif { border-color: #8b5cf6; background: #7c3aed; color: #fff; }
        .sp-lot-pilih { height: 1.875rem; padding: 0 1.75rem 0 .65rem; border-radius: 999px; font-size: .75rem; font-weight: 600; }
        .sp-cari-hasil { position: absolute; left: 0; right: 0; top: calc(100% + 4px); z-index: 30; }
        .sp-cari:focus { border-color: #a78bfa; box-shadow: 0 0 0 3px rgb(139 92 246 / .2); }
    </style>

    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">

        {{-- ===== HEADER ===== --}}
        <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="text-[11px] font-bold uppercase tracking-[0.16em] text-zinc-500">{{ $proyek?->nama_proyek ?? __('Proyek') }}</p>
                <flux:heading size="xl" class="mt-1">{{ __('Siteplan') }}</flux:heading>
                <flux:subheading>
                    {{ __('Keadaan penjualan tiap kavling') }}
                </flux:subheading>
            </div>
            <div class="text-xs text-zinc-500 sm:text-right">
                <div class="font-semibold text-zinc-700 dark:text-zinc-300">{{ __('Data langsung dari sistem') }}</div>
                <div>{{ __('Per') }} {{ now()->translatedFormat('d M Y, H:i') }}</div>
            </div>
        </div>

        @if (! $proyek)
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-6 text-center text-sm text-amber-800 dark:border-amber-900/40 dark:bg-amber-950/30 dark:text-amber-200">
                {{ __('Pilih proyek dulu di picker "Proyek Aktif" pada sidebar kiri.') }}
            </div>
        @elseif (! $ukuran)
            <div class="rounded-lg border border-zinc-200 bg-white p-6 text-center text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300">
                {{ __('Proyek ini belum punya gambar siteplan. Gambarnya diunggah di Master › Proyek, lalu kavlingnya dipetakan lewat Mapping Siteplan.') }}
            </div>
        @else
            <script>
                window.siteplanPenjualan = function (rincian, blok, lebar, tinggi, bingkai, daftarLot, jumlah, total) {
                    return {
                        rincian, blok, lebar, tinggi, bingkai, daftarLot, jumlah, total,
                        sorot: '',
                        lot: '',
                        pilih: null,
                        pilihBlok: null,
                        cari: '',
                        tip: null,
                        pesan: '',
                        penuh: false,
                        pz: null,
                        skala: 1,
                        lebarWadah: 0,
                        tinggiWadah: 0,
                        awal: null,
                        animasi: null,
                        sebelum: null,
                        jedaPesan: null,

                        // Peta langsung tampil pas di bingkai awal; pustaka geser-perbesar menyusul
                        // dari dua CDN bergantian — dari sebagian jaringan salah satunya tidak
                        // terjangkau. Yang gagal atau lambat dilewati.
                        mulai() {
                            this.ukur();
                            this.$refs.scene.style.transform = this.matriksAwal();
                            const sumber = [
                                'https://cdn.jsdelivr.net/npm/panzoom@9.4.3/dist/panzoom.min.js',
                                'https://unpkg.com/panzoom@9.4.3/dist/panzoom.min.js',
                            ];
                            let selesai = false;
                            const siap = () => {
                                if (selesai || ! window.panzoom) return;
                                selesai = true;
                                this.pasang();
                            };
                            const muat = (i) => {
                                if (window.panzoom) return siap();
                                if (i >= sumber.length) return;
                                const s = document.createElement('script');
                                s.src = sumber[i];
                                s.onload = siap;
                                s.onerror = () => muat(i + 1);
                                document.head.appendChild(s);
                                setTimeout(() => { if (! window.panzoom) muat(i + 1); }, 8000);
                            };
                            muat(0);
                        },

                        destroy() {
                            cancelAnimationFrame(this.animasi);
                            if (this.penuh) document.documentElement.style.overflow = '';
                            if (this.pz) { try { this.pz.dispose(); } catch (e) {} }
                        },

                        ukur() {
                            const wadah = this.$refs.wadah, scene = this.$refs.scene;
                            this.lebarWadah = wadah.clientWidth;
                            this.tinggiWadah = wadah.clientHeight;
                            this.skala = Math.min(this.lebarWadah / this.lebar, this.tinggiWadah / this.tinggi);
                            scene.style.width = (this.lebar * this.skala) + 'px';
                            scene.style.height = (this.tinggi * this.skala) + 'px';
                        },

                        bingkaiAwal() {
                            const k = this.bingkai ?? [0, 0, this.lebar, this.tinggi];
                            return { x: (k[0] + k[2]) / 2, y: (k[1] + k[3]) / 2, z: Math.max(1, this.skalaKotak(k, 1.06)) };
                        },

                        matriksAwal() {
                            const b = this.bingkaiAwal(), n = this.skala * b.z;
                            return 'matrix(' + b.z + ', 0, 0, ' + b.z + ', ' + (this.lebarWadah / 2 - b.x * n) + ', ' + (this.tinggiWadah / 2 - b.y * n) + ')';
                        },

                        // Pustaka dipasang (ulang) — saat pertama, saat ukuran peta berubah, dan saat
                        // masuk/keluar layar penuh. Yang sedang terlihat dipertahankan.
                        pasang() {
                            if (! window.panzoom) {
                                this.ukur();
                                this.$refs.scene.style.transform = this.matriksAwal();
                                return;
                            }
                            const lama = this.pz
                                ? { t: this.pz.getTransform(), n: this.skala * this.pz.getTransform().scale, w: this.lebarWadah, h: this.tinggiWadah }
                                : null;
                            if (this.pz) { try { this.pz.dispose(); } catch (e) {} }
                            this.ukur();
                            this.pz = window.panzoom(this.$refs.scene, {
                                maxZoom: 14,
                                minZoom: 0.6,
                                bounds: true,
                                boundsPadding: 0.15,
                                smoothScroll: false,
                                zoomDoubleClickSpeed: 1,
                                // Di halaman biasa roda tetikus menggulir halaman (perbesar dengan Ctrl);
                                // di layar penuh roda langsung memperbesar.
                                beforeWheel: (e) => ! this.penuh && ! e.ctrlKey && ! e.metaKey,
                            });
                            if (lama) {
                                this.pusatkan((lama.w / 2 - lama.t.x) / lama.n, (lama.h / 2 - lama.t.y) / lama.n, lama.n / this.skala);
                            } else {
                                const b = this.bingkaiAwal();
                                this.pusatkan(b.x, b.y, b.z);
                            }
                        },

                        pusatkan(x, y, z) {
                            this.pz.zoomAbs(0, 0, z);
                            this.pz.moveTo(this.lebarWadah / 2 - x * this.skala * z, this.tinggiWadah / 2 - y * this.skala * z);
                        },

                        awalPeta() {
                            if (! this.pz) return;
                            this.tutup();
                            const b = this.bingkaiAwal();
                            this.terbang(b.x, b.y, b.z);
                        },

                        // Bagian peta yang tidak tertutup kartu: di layar lebar kartunya di kiri
                        // bawah, di HP membentang di bawah.
                        area() {
                            const k = this.$refs.kartu;
                            const a = { x: 0, y: 0, w: this.lebarWadah, h: this.tinggiWadah };
                            if (! k || ! (this.pilih || this.pilihBlok)) return a;
                            if (a.w >= 640) {
                                const kanan = k.offsetLeft + k.offsetWidth;
                                return { x: kanan, y: 0, w: a.w - kanan, h: a.h };
                            }
                            return { x: 0, y: 0, w: a.w, h: Math.max(a.h * 0.4, k.offsetTop) };
                        },

                        // Perbesaran yang memuat kotak [x0, y0, x1, y1] (piksel gambar) di bagian yang terlihat.
                        skalaKotak([x0, y0, x1, y1], ruang = 1.3) {
                            const a = this.area();
                            return Math.min(a.w / ((x1 - x0) * this.skala * ruang), a.h / ((y1 - y0) * this.skala * ruang));
                        },

                        terlihat(x, y) {
                            const t = this.pz.getTransform(), a = this.area(), m = 40;
                            const sx = t.x + x * this.skala * t.scale, sy = t.y + y * this.skala * t.scale;
                            return sx > a.x + m && sx < a.x + a.w - m && sy > a.y + m && sy < a.y + a.h - m;
                        },

                        // Bawa titik gambar (x, y) ke tengah bagian yang terlihat pada perbesaran z —
                        // beranimasi, kecuali pengguna memilih gerak dikurangi.
                        terbang(x, y, z) {
                            if (! this.pz) return;
                            z = Math.min(14, Math.max(0.6, z));
                            const a = this.area(), ax = a.x + a.w / 2, ay = a.y + a.h / 2;
                            const t = this.pz.getTransform(), s0 = t.scale;
                            const x0 = (ax - t.x) / (this.skala * s0), y0 = (ay - t.y) / (this.skala * s0);
                            const pasang = (s, px, py) => {
                                this.pz.zoomAbs(0, 0, s);
                                this.pz.moveTo(ax - px * this.skala * s, ay - py * this.skala * s);
                            };
                            cancelAnimationFrame(this.animasi);
                            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                                pasang(z, x, y);
                                return;
                            }
                            const awal = performance.now(), lama = 480;
                            const langkah = (kini) => {
                                const p = Math.min(1, (kini - awal) / lama);
                                const e = p < 0.5 ? 4 * p * p * p : 1 - Math.pow(-2 * p + 2, 3) / 2;
                                pasang(s0 * Math.pow(z / s0, e), x0 + (x - x0) * e, y0 + (y - y0) * e);
                                if (p < 1) this.animasi = requestAnimationFrame(langkah);
                            };
                            this.animasi = requestAnimationFrame(langkah);
                        },

                        perbesar(f) {
                            if (! this.pz) return;
                            this.pz.smoothZoom(this.lebarWadah / 2, this.tinggiWadah / 2, f);
                        },

                        async layarPenuh() {
                            this.penuh = ! this.penuh;
                            this.tip = null;
                            document.documentElement.style.overflow = this.penuh ? 'hidden' : '';
                            await this.$nextTick();
                            this.pasang();
                        },

                        ubahUkuran() {
                            // Di HP, bilah alamat yang muncul-hilang mengubah tinggi layar saat
                            // halaman digulir — peta hanya disusun ulang bila lebarnya berubah.
                            if (this.$refs.wadah && this.$refs.wadah.clientWidth !== this.lebarWadah) this.pasang();
                        },

                        esc() {
                            if (this.pilih || this.pilihBlok) this.tutupKartu();
                            else if (this.penuh) this.layarPenuh();
                        },

                        // Roda tetikus tanpa Ctrl menggulir halaman — beri tahu cara memperbesarnya.
                        gulir(e) {
                            if (this.penuh || e.ctrlKey || e.metaKey) return;
                            this.pesan = @js(__('Tekan Ctrl sambil menggulir untuk memperbesar peta'));
                            clearTimeout(this.jedaPesan);
                            this.jedaPesan = setTimeout(() => this.pesan = '', 1300);
                        },

                        // Ketuk = tekan lalu lepas tanpa bergeser; seret tetap untuk menggeser peta.
                        tekan(e) {
                            this.awal = { x: e.clientX, y: e.clientY, t: Date.now() };
                            this.tip = null;
                        },
                        lepas(e) {
                            const a = this.awal;
                            this.awal = null;
                            if (! a || Math.hypot(e.clientX - a.x, e.clientY - a.y) > 8 || Date.now() - a.t > 600) return;
                            const el = document.elementFromPoint(e.clientX, e.clientY);
                            const unit = el?.closest('[data-u]'), blokEl = el?.closest('[data-blok]');
                            if (unit) this.bukaUnit(Number(unit.dataset.u));
                            else if (blokEl) this.bukaBlok(blokEl.dataset.blok);
                            else this.tutup();
                        },

                        // Label cepat saat tetikus berada di atas kavling (layar lebar saja).
                        arah(e) {
                            const g = e.pointerType === 'mouse' && ! e.buttons ? e.target.closest?.('[data-u]') : null;
                            if (! g) {
                                this.tip = null;
                                return;
                            }
                            const u = this.rincian[g.dataset.u], r = this.$refs.wadah.getBoundingClientRect();
                            this.tip = { kode: u.kode, teks: u.konsumen ?? u.label, x: e.clientX - r.left, y: e.clientY - r.top };
                        },

                        tandai(id, nama) {
                            const scene = this.$refs.scene;
                            scene.querySelector('.sp-dipilih')?.classList.remove('sp-dipilih');
                            scene.querySelector('.sp-blok-aktif')?.classList.remove('sp-blok-aktif');
                            if (id) scene.querySelector('[data-u="' + id + '"]')?.classList.add('sp-dipilih');
                            if (nama) scene.querySelector('[data-blok="' + nama + '"]')?.classList.add('sp-blok-aktif');
                        },

                        // Tampilan sebelum kartu pertama dibuka — dipulihkan saat kartu ditutup
                        // dengan × atau Esc, supaya mendekat ke unit atau blok bisa dibatalkan.
                        ingatTampilan() {
                            if (this.pilih || this.pilihBlok || ! this.pz) return;
                            const t = this.pz.getTransform();
                            this.sebelum = { x: t.x, y: t.y, n: this.skala * t.scale, w: this.lebarWadah, h: this.tinggiWadah };
                        },

                        // Kavling diketuk: rinciannya dibuka dan peta mendekat ke bloknya — cukup dekat
                        // untuk membaca nomor unit. Bila sudah sedekat itu, peta hanya bergeser seperlunya.
                        async bukaUnit(id) {
                            const u = this.rincian[id];
                            if (! u) return;
                            this.ingatTampilan();
                            this.cari = '';
                            this.tip = null;
                            this.pilihBlok = null;
                            this.pilih = u;
                            this.tandai(id);
                            if (! this.pz) return;
                            await this.$nextTick();
                            const kini = this.pz.getTransform().scale;
                            const b = this.blok[u.blok];
                            const zBaca = 30 / (Math.max(u.sisi, 1) * this.skala);
                            const zBlok = b ? this.skalaKotak(b.kotak) : zBaca;
                            const z = Math.min(Math.max(zBlok, zBaca), zBaca * 2.5);
                            if (kini >= z * 0.9) {
                                if (! this.terlihat(u.x, u.y)) this.terbang(u.x, u.y, kini);
                                return;
                            }
                            if (b && z <= zBlok) {
                                this.terbang((b.kotak[0] + b.kotak[2]) / 2, (b.kotak[1] + b.kotak[3]) / 2, z);
                            } else {
                                this.terbang(u.x, u.y, z);
                            }
                        },

                        // Sela di dalam blok diketuk: peta memuat seluruh blok, kartu menampilkan ringkasannya.
                        async bukaBlok(nama) {
                            const b = this.blok[nama];
                            if (! b) return;
                            this.ingatTampilan();
                            this.tip = null;
                            this.pilih = null;
                            this.pilihBlok = nama;
                            this.tandai(null, nama);
                            if (! this.pz) return;
                            await this.$nextTick();
                            this.terbang((b.kotak[0] + b.kotak[2]) / 2, (b.kotak[1] + b.kotak[3]) / 2, Math.min(10, this.skalaKotak(b.kotak)));
                        },

                        tutup() {
                            this.tandai(null);
                            this.pilih = null;
                            this.pilihBlok = null;
                            this.sebelum = null;
                        },

                        tutupKartu() {
                            const s = this.sebelum;
                            this.tutup();
                            if (s) this.terbang((s.w / 2 - s.x) / s.n, (s.h / 2 - s.y) / s.n, s.n / this.skala);
                        },

                        // LOT dipilih: kavling lain diredupkan (aturan CSS per LOT) dan peta memuat
                        // kawasan LOT itu. Kembali ke Semua = kembali ke bingkai awal.
                        aturLot(kode) {
                            this.lot = String(kode);
                            this.tutup();
                            const k = this.lot ? this.daftarLot[this.lot]?.kotak : null;
                            if (k) {
                                this.terbang((k[0] + k[2]) / 2, (k[1] + k[3]) / 2, Math.min(10, this.skalaKotak(k, 1.15)));
                            } else if (! this.lot) {
                                const b = this.bingkaiAwal();
                                this.terbang(b.x, b.y, b.z);
                            }
                        },

                        namaLot(kode) {
                            return kode === 'non' ? @js(__('Non Lot')) : 'LOT ' + kode;
                        },

                        // Jumlah di kartu mengikuti LOT terpilih.
                        get totalTerpilih() {
                            return this.lot ? (this.daftarLot[this.lot]?.total ?? 0) : this.total;
                        },
                        angka(kategori) {
                            return (this.lot ? this.daftarLot[this.lot]?.jumlah?.[kategori] : this.jumlah[kategori]) ?? 0;
                        },
                        persen(kategori) {
                            return this.totalTerpilih ? Math.round(this.angka(kategori) / this.totalTerpilih * 100) : 0;
                        },

                        // Kode unit dalam bentuk apa pun (CD-20, CD20, cd 20, CD-08) atau nama konsumen.
                        get hasil() {
                            const q = this.cari.trim().toUpperCase();
                            if (q.length < 2) return [];
                            const kode = q.replace(/[\s-]+/g, '').match(/^([A-Z]+)0*(\d+)$/);
                            return Object.entries(this.rincian)
                                .filter(([, u]) => kode
                                    ? u.blok === kode[1] && u.nomor === Number(kode[2])
                                    : q.length >= 3 && (u.konsumen ?? '').includes(q))
                                .slice(0, 8)
                                .map(([id, u]) => ({ id: Number(id), ...u }));
                        },
                    };
                };
            </script>

            <div class="sp" wire:key="siteplan-{{ $proyek->id }}"
                 x-data="siteplanPenjualan(@js($rincian), @js($blok), {{ $ukuran[0] }}, {{ $ukuran[1] }}, @js($bingkai), @js($daftarLot), @js($jumlah), {{ $total }})"
                 x-init="mulai()"
                 @keydown.escape.window="esc()"
                 @resize.window.debounce.300ms="ubahUkuran()">

                {{-- ===== KETERANGAN WARNA (ketuk untuk menyorot) ===== --}}
                <div class="mb-3 grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                    @foreach (SiteplanService::KATEGORI as $kode => $label)
                        @php $n = (int) ($jumlah[$kode] ?? 0); @endphp
                        <button type="button" @click="sorot = sorot === '{{ $kode }}' ? '' : '{{ $kode }}'"
                                class="sp-kartu rounded-2xl border bg-white text-left transition-all dark:bg-zinc-900"
                                :class="sorot === '{{ $kode }}' ? 'border-violet-500 ring-2 ring-violet-500/30' : 'border-zinc-200 hover:border-violet-300 dark:border-zinc-700'"
                                :aria-pressed="sorot === '{{ $kode }}'"
                                @if ($kode === 'draft') title="{{ __('Status Draft di Data Rumah — belum dibuka untuk dijual') }}" @endif>
                            <div class="flex items-center gap-2">
                                <span @class(['sp-cicip', 'sp-cicip-draft' => $kode === 'draft'])
                                      @if ($kode !== 'draft') style="background: var(--sp-{{ $kode }})" @endif></span>
                                <span class="text-[10px] font-bold uppercase leading-tight tracking-wider text-zinc-500">{{ $label }}</span>
                            </div>
                            <div class="mt-1 flex items-baseline gap-2">
                                <span class="sp-angka font-mono font-bold tabular-nums text-zinc-900 dark:text-white"
                                      x-text="angka('{{ $kode }}').toLocaleString('id-ID')">{{ number_format($n, 0, ',', '.') }}</span>
                                <span class="text-xs text-zinc-500" x-text="persen('{{ $kode }}') + '%'">{{ $total > 0 ? round($n / $total * 100) : 0 }}%</span>
                            </div>
                        </button>
                    @endforeach
                </div>

                {{-- ===== SARING PER LOT ===== --}}
                @if ($daftarLot->count() > 1)
                    <div class="sp-lot mb-3" role="group" aria-label="{{ __('Saring per LOT') }}">
                        <span class="sp-lot-judul">LOT</span>
                        <button type="button" class="sp-lot-pil" :class="! lot && 'sp-lot-aktif'" :aria-pressed="! lot" @click="aturLot('')">{{ __('Semua') }}</button>
                        @foreach ($daftarLot as $kode => $l)
                            <button type="button" class="sp-lot-pil" :class="lot === '{{ $kode }}' && 'sp-lot-aktif'" :aria-pressed="lot === '{{ $kode }}'"
                                    @click="aturLot(lot === '{{ $kode }}' ? '' : '{{ $kode }}')"
                                    title="{{ __(':n kavling', ['n' => $l['total']]) }}">{{ $kode === 'non' ? __('Non Lot') : $kode }}</button>
                        @endforeach
                    </div>
                @endif

                <div class="mb-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs text-zinc-500">
                    <span x-show="! lot">{{ __('Total') }} <b class="text-zinc-800 dark:text-zinc-200">{{ number_format($total, 0, ',', '.') }}</b> {{ __('kavling') }}</span>
                    <span x-show="lot" x-cloak>
                        <b class="text-zinc-800 dark:text-zinc-200" x-text="namaLot(lot)"></b> ·
                        <b class="text-zinc-800 dark:text-zinc-200" x-text="totalTerpilih"></b> {{ __('dari') }} {{ number_format($total, 0, ',', '.') }} {{ __('kavling') }} —
                        <button type="button" @click="aturLot('')" class="font-semibold text-violet-700 underline dark:text-violet-400">{{ __('semua LOT') }}</button>
                    </span>
                    <span x-show="sorot" x-cloak>
                        {{ __('Menyorot satu kelompok —') }}
                        <button type="button" @click="sorot = ''" class="font-semibold text-violet-700 underline dark:text-violet-400">{{ __('tampilkan semua') }}</button>
                    </span>
                    @if ($belumDipetakan->isNotEmpty())
                        <span class="text-amber-700 dark:text-amber-400" title="{{ $belumDipetakan->implode(', ') }}">
                            {{ __(':n unit belum ada di peta', ['n' => $belumDipetakan->count()]) }}
                        </span>
                    @endif
                </div>

                {{-- ===== CARI ===== --}}
                <div class="relative mb-2" @click.outside="cari = ''">
                    <div class="relative">
                        <flux:icon.magnifying-glass class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-zinc-400" />
                        <input x-model="cari" type="search" autocomplete="off"
                               @keydown.enter.prevent="hasil.length && bukaUnit(hasil[0].id)"
                               @keydown.escape.stop="cari = ''"
                               placeholder="{{ __('Cari unit (AD-07) atau konsumen') }}"
                               class="sp-cari w-full rounded-lg border border-zinc-200 bg-white py-2 pl-9 pr-3 text-sm text-zinc-900 placeholder:text-zinc-400 focus:outline-none dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
                    </div>
                    <div x-show="hasil.length" x-cloak
                         class="sp-cari-hasil overflow-hidden rounded-xl border border-zinc-200 bg-white shadow-lg dark:border-zinc-700 dark:bg-zinc-900">
                        <template x-for="h in hasil" :key="h.id">
                            <button type="button" @click="bukaUnit(h.id)"
                                    class="flex w-full items-center gap-3 px-3 py-2 text-left text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                <span class="font-mono font-bold text-zinc-900 dark:text-white" x-text="h.kode"></span>
                                <span class="min-w-0 flex-1 truncate text-zinc-600 dark:text-zinc-400" x-text="h.konsumen ?? h.label"></span>
                            </button>
                        </template>
                    </div>
                </div>

                {{-- ===== PETA ===== --}}
                <div class="sp-peta rounded-2xl border border-zinc-200 dark:border-zinc-700" x-ref="wadah"
                     :class="penuh && 'sp-penuh'" @wheel="gulir($event)">
                    <div class="sp-scene" x-ref="scene" @pointerdown="tekan($event)" @pointerup="lepas($event)"
                         @pointermove="arah($event)" @pointerleave="tip = null">
                        <svg viewBox="0 0 {{ $ukuran[0] }} {{ $ukuran[1] }}" :data-sorot="sorot" :data-lot-pilih="lot" xmlns="http://www.w3.org/2000/svg">
                            <style>
                                @foreach ($daftarLot->keys() as $kode)
                                    [data-lot-pilih="{{ $kode }}"] .sp-u:not([data-lot="{{ $kode }}"]) { opacity: .12; }
                                @endforeach
                            </style>
                            <defs>
                                <pattern id="sp-arsir" width="14" height="14" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                                    <rect width="14" height="14" fill="var(--sp-draft)" />
                                    <rect width="5" height="14" fill="var(--sp-draft-garis)" />
                                </pattern>
                            </defs>
                            <image href="{{ asset('storage/'.$proyek->siteplan) }}" width="{{ $ukuran[0] }}" height="{{ $ukuran[1] }}" />
                            {{-- Bidang tiap blok di bawah kavling: menangkap ketukan di sela dan lingkaran nama blok. --}}
                            @foreach ($blok as $nama => $b)
                                <rect class="sp-blok" data-blok="{{ $nama }}" rx="16"
                                      x="{{ $b['kotak'][0] - 16 }}" y="{{ $b['kotak'][1] - 16 }}"
                                      width="{{ $b['kotak'][2] - $b['kotak'][0] + 32 }}" height="{{ $b['kotak'][3] - $b['kotak'][1] + 32 }}" />
                            @endforeach
                            @foreach ($unit as $u)
                                <g class="sp-u sp-{{ $u['kategori'] }}" data-u="{{ $u['id'] }}" data-lot="{{ $u['lot'] ?? 'non' }}">
                                    <polygon points="{{ $u['titik'] }}" />
                                    <text x="{{ $u['label_x'] }}" y="{{ $u['label_y'] }}" font-size="{{ $u['label_besar'] }}">{{ str_pad((string) $u['nomor'], 2, '0', STR_PAD_LEFT) }}</text>
                                </g>
                            @endforeach
                        </svg>
                    </div>

                    {{-- Lapisan di atas peta menghentikan sentuhan supaya tidak ditangkap sebagai
                         geseran peta — tanpa ini tombolnya tidak bisa diketuk di HP. --}}

                    {{-- Keterangan warna di layar penuh (kartu jumlah di atas tidak terlihat) --}}
                    <div class="sp-legenda" x-show="penuh" x-cloak @touchstart.stop @mousedown.stop>
                        @foreach (SiteplanService::KATEGORI as $kode => $label)
                            <button type="button" @click="sorot = sorot === '{{ $kode }}' ? '' : '{{ $kode }}'"
                                    class="inline-flex items-center gap-1.5 rounded-full border bg-white px-2.5 py-1 text-xs font-semibold text-zinc-700 shadow-md dark:bg-zinc-800 dark:text-zinc-200"
                                    :class="sorot === '{{ $kode }}' ? 'border-violet-500 ring-2 ring-violet-500/30' : 'border-zinc-200 dark:border-zinc-700'">
                                <span @class(['sp-cicip', 'sp-cicip-draft' => $kode === 'draft'])
                                      @if ($kode !== 'draft') style="background: var(--sp-{{ $kode }})" @endif></span>
                                {{ $label }}
                                <span class="font-mono tabular-nums text-zinc-500" x-text="angka('{{ $kode }}')">{{ (int) ($jumlah[$kode] ?? 0) }}</span>
                            </button>
                        @endforeach
                        @if ($daftarLot->count() > 1)
                            <select :value="lot" @change="aturLot($event.target.value)" aria-label="{{ __('Saring per LOT') }}"
                                    class="sp-lot-pilih border bg-white text-zinc-700 shadow-md dark:bg-zinc-800 dark:text-zinc-200"
                                    :class="lot ? 'border-violet-500 ring-2 ring-violet-500/30' : 'border-zinc-200 dark:border-zinc-700'">
                                <option value="">{{ __('Semua LOT') }}</option>
                                @foreach ($daftarLot->keys() as $kode)
                                    <option value="{{ $kode }}">{{ $kode === 'non' ? __('Non Lot') : 'LOT '.$kode }}</option>
                                @endforeach
                            </select>
                        @endif
                    </div>

                    {{-- Tombol peta --}}
                    <div class="sp-alat" @touchstart.stop @mousedown.stop>
                        @foreach ([['plus', 'perbesar(1.6)', __('Perbesar')], ['minus', 'perbesar(0.625)', __('Perkecil')], ['map', 'awalPeta()', __('Tampilkan seluruh peta')]] as [$ikon, $aksi, $judul])
                            <button type="button" @click="{{ $aksi }}" title="{{ $judul }}" aria-label="{{ $judul }}"
                                    class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 bg-white text-zinc-700 shadow-md active:scale-95 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                                <flux:icon :name="$ikon" class="size-4" />
                            </button>
                        @endforeach
                        <button type="button" @click="layarPenuh()"
                                :title="penuh ? @js(__('Keluar dari layar penuh')) : @js(__('Layar penuh'))"
                                :aria-label="penuh ? @js(__('Keluar dari layar penuh')) : @js(__('Layar penuh'))"
                                class="inline-flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 bg-white text-zinc-700 shadow-md active:scale-95 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">
                            <flux:icon.arrows-pointing-out class="size-4" x-show="! penuh" />
                            <flux:icon.arrows-pointing-in class="size-4" x-show="penuh" x-cloak />
                        </button>
                    </div>

                    {{-- Petunjuk saat roda tetikus dipakai tanpa Ctrl --}}
                    <div class="sp-pesan" x-show="pesan" x-cloak x-transition.opacity.duration.150ms x-text="pesan"></div>

                    {{-- Label cepat saat tetikus di atas kavling --}}
                    <div class="sp-tip" x-show="tip" x-cloak :style="tip && ('left:' + tip.x + 'px;top:' + tip.y + 'px')">
                        <b class="font-mono" x-text="tip?.kode"></b>
                        <span x-text="tip?.teks"></span>
                    </div>

                    {{-- Rincian kavling atau ringkasan blok yang diketuk --}}
                    <div class="sp-rinci rounded-2xl border border-zinc-200 bg-white shadow-xl dark:border-zinc-700 dark:bg-zinc-900"
                         x-ref="kartu" x-show="pilih || pilihBlok" x-cloak x-transition.opacity.duration.150ms
                         @touchstart.stop @mousedown.stop @wheel.stop>
                        <template x-if="pilih">
                            <div>
                                <div class="flex items-start gap-3">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                            <span class="font-mono text-xl font-bold text-zinc-900 dark:text-white" x-text="pilih.kode"></span>
                                            <span class="inline-flex items-center gap-1.5 text-xs font-semibold text-zinc-700 dark:text-zinc-300">
                                                <span class="sp-cicip" :class="pilih.kategori === 'draft' && 'sp-cicip-draft'"
                                                      :style="pilih.kategori !== 'draft' && ('background: var(--sp-' + pilih.kategori + ')')"></span>
                                                <span x-text="pilih.label"></span>
                                            </span>
                                        </div>
                                        <div class="mt-0.5 text-xs text-zinc-500" x-text="pilih.tipe ?? ''"></div>
                                    </div>
                                    <button type="button" @click="tutupKartu()" aria-label="{{ __('Tutup') }}" title="{{ __('Tutup') }}"
                                            class="-mr-1 -mt-1 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-800">
                                        <flux:icon.x-mark class="size-4" />
                                    </button>
                                </div>

                                <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm font-semibold">
                                    <template x-if="pilih.spr_url">
                                        <a :href="pilih.spr_url" wire:navigate
                                           class="inline-flex items-center gap-1 text-violet-700 hover:underline dark:text-violet-400">
                                            {{ __('Buka SPR') }} <flux:icon.arrow-right class="size-3.5" />
                                        </a>
                                    </template>
                                    <button type="button" @click="bukaBlok(pilih.blok)" x-show="blok[pilih.blok]"
                                            class="text-zinc-600 hover:underline dark:text-zinc-300">
                                        {{ __('Lihat blok') }} <span x-text="pilih.blok"></span>
                                    </button>
                                </div>

                                <dl class="sp-dl mt-3 text-sm">
                                    <dt class="text-zinc-500" x-show="pilih.konsumen">{{ __('Konsumen') }}</dt>
                                    <dd class="font-medium text-zinc-900 dark:text-white" x-show="pilih.konsumen" x-text="pilih.konsumen"></dd>
                                    <dt class="text-zinc-500" x-show="pilih.sales">{{ __('Sales') }}</dt>
                                    <dd class="text-zinc-800 dark:text-zinc-200" x-show="pilih.sales" x-text="pilih.sales"></dd>
                                    <dt class="text-zinc-500" x-show="pilih.tanggal_spr">{{ __('Tanggal SPR') }}</dt>
                                    <dd class="text-zinc-800 dark:text-zinc-200" x-show="pilih.tanggal_spr" x-text="pilih.tanggal_spr"></dd>
                                    <dt class="text-zinc-500" x-show="pilih.bayar">{{ __('Cara bayar') }}</dt>
                                    <dd class="text-zinc-800 dark:text-zinc-200" x-show="pilih.bayar" x-text="pilih.bayar"></dd>
                                    <dt class="text-zinc-500" x-show="pilih.tahap && pilih.kategori !== 'akad'">{{ __('Tahap') }}</dt>
                                    <dd class="text-zinc-800 dark:text-zinc-200" x-show="pilih.tahap && pilih.kategori !== 'akad'" x-text="pilih.tahap"></dd>
                                    <dt class="text-zinc-500" x-show="pilih.tanggal_akad">{{ __('Tanggal akad') }}</dt>
                                    <dd class="text-zinc-800 dark:text-zinc-200" x-show="pilih.tanggal_akad" x-text="pilih.tanggal_akad"></dd>
                                    <dt class="text-zinc-500" x-show="pilih.harga" x-text="pilih.konsumen ? @js(__('Harga SPR')) : @js(__('Harga jual'))"></dt>
                                    <dd class="font-mono tabular-nums text-zinc-800 dark:text-zinc-200" x-show="pilih.harga" x-text="pilih.harga"></dd>
                                    <dt class="text-zinc-500">{{ __('Progres bangun') }}</dt>
                                    <dd class="text-zinc-800 dark:text-zinc-200">
                                        <span x-text="pilih.lot ? (pilih.progres ?? '0') + '% · LOT ' + pilih.lot : @js(__('Belum dibangun'))"></span>
                                        <div class="sp-bar" x-show="pilih.lot"><i :style="'width:' + Math.min(100, pilih.progres_angka ?? 0) + '%'"></i></div>
                                    </dd>
                                </dl>
                            </div>
                        </template>

                        <template x-if="pilihBlok && ! pilih">
                            <div>
                                <div class="flex items-start gap-3">
                                    <div class="min-w-0 flex-1">
                                        <div class="font-mono text-xl font-bold text-zinc-900 dark:text-white">{{ __('Blok') }} <span x-text="pilihBlok"></span></div>
                                        <div class="mt-0.5 text-xs text-zinc-500"><span x-text="blok[pilihBlok].total"></span> {{ __('kavling') }}</div>
                                    </div>
                                    <button type="button" @click="tutupKartu()" aria-label="{{ __('Tutup') }}" title="{{ __('Tutup') }}"
                                            class="-mr-1 -mt-1 inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-zinc-500 hover:bg-zinc-100 dark:hover:bg-zinc-800">
                                        <flux:icon.x-mark class="size-4" />
                                    </button>
                                </div>
                                <dl class="mt-3 space-y-1.5 text-sm">
                                    @foreach (SiteplanService::KATEGORI as $kode => $label)
                                        <div class="flex items-center gap-2" :class="! blok[pilihBlok].jumlah['{{ $kode }}'] && 'opacity-40'">
                                            <span @class(['sp-cicip', 'sp-cicip-draft' => $kode === 'draft'])
                                                  @if ($kode !== 'draft') style="background: var(--sp-{{ $kode }})" @endif></span>
                                            <dt class="flex-1 text-zinc-600 dark:text-zinc-300">{{ $label }}</dt>
                                            <dd class="font-mono font-bold tabular-nums text-zinc-900 dark:text-white" x-text="blok[pilihBlok].jumlah['{{ $kode }}'] ?? 0"></dd>
                                        </div>
                                    @endforeach
                                </dl>
                                <p class="mt-3 text-xs text-zinc-500">{{ __('Ketuk kavling untuk rinciannya.') }}</p>
                            </div>
                        </template>
                    </div>
                </div>
                <p class="mt-2 text-xs text-zinc-500">
                    {{ __('Ketuk kavling untuk rinciannya, atau sela di dalam blok untuk ringkasan blok · cubit atau Ctrl + gulir untuk memperbesar · seret untuk menggeser.') }}
                </p>
            </div>
        @endif
    </div>
</section>
