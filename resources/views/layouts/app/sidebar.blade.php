<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
        @include('partials.erp-head')
        @if (\App\Support\ModeLihat::aktif())
            @include('partials.mode-lihat')
        @endif
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        {{-- Sidebar item: izinkan wrap multi-baris untuk label panjang --}}
        <style>
            [data-flux-sidebar-item] {
                height: auto !important;
                min-height: 2rem !important;
                padding-top: 0.4rem !important;
                padding-bottom: 0.4rem !important;
            }
            [data-flux-sidebar-item] [data-content] {
                white-space: normal !important;
                text-overflow: clip !important;
                overflow: visible !important;
                line-height: 1.25 !important;
            }

            /* Print — hide semua UI chrome, keep konten saja */
            @media print {
                @page { margin: 10mm; }
                body { background: white !important; }
                [data-flux-sidebar],
                [data-flux-header],
                [data-flux-toast-group],
                [data-flux-modal],
                [data-flux-dropdown-menu] { display: none !important; }
                /* Notif bell + user menu fixed top-right */
                .fixed.right-4.top-3,
                .fixed.top-3.right-4 { display: none !important; }
                /* Tombol print sendiri jangan ikut ter-print */
                .print\:hidden { display: none !important; }
                /* Konten full width saat print (main slot) */
                body > main,
                body > div:not([data-flux-sidebar]):not([data-flux-header]) {
                    margin-left: 0 !important;
                    max-width: 100% !important;
                }
                /* Container Tailwind — remove padding */
                .max-w-screen-xl, .max-w-screen-2xl {
                    max-width: 100% !important;
                    padding-left: 0 !important;
                    padding-right: 0 !important;
                }
            }
        </style>
        @php
            // Semua izin yang membuka halaman ber-lingkup proyek harus ada di sini.
            // Kalau ada yang terlewat, pemiliknya kehilangan pemilih proyek sementara
            // halamannya sendiri menuntut proyek dipilih dulu — buntu total.
            $bolehPilihProyek = auth()->user()?->canAny([
                'master.kelola', 'master.proyek.kelola', 'master.tipe.kelola', 'master.rumah.kelola',
                'spr.lihat', 'spr.approve', 'pembayaran.kelola',
                'pemberkasan.kelola', 'pemberkasan.lihat',
                'matrix.lihat', 'teknik.rumah.lihat', 'laporan.lihat',
                'legal.lihat', 'legal.pengajuan.kelola', 'legal.sertifikat.kelola', 'legal.serahterima.kelola',
            ]) ?? false;
            $punyaLonceng = \App\Support\Notifikasi::punyaLonceng(auth()->user());
        @endphp

        <flux:sidebar sticky collapsible class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('dashboard') }}" wire:navigate />
                <flux:sidebar.collapse />
            </flux:sidebar.header>


            <flux:sidebar.nav>
                <flux:sidebar.group :heading="__('Platform')" class="grid">
                    <flux:sidebar.item icon="home" :href="route('dashboard')" :current="request()->routeIs('dashboard')" wire:navigate>
                        {{ __('Dashboard') }}
                    </flux:sidebar.item>
                    @canany(['matrix.lihat', 'matrix.kelola'])
                        <flux:sidebar.item icon="map" :href="route('siteplan.index')" :current="request()->routeIs('siteplan.*')" wire:navigate>
                            {{ __('Siteplan') }}
                        </flux:sidebar.item>
                    @endcanany
                </flux:sidebar.group>

                @canany([
                    'master.kelola', 'master.perusahaan.kelola', 'master.proyek.kelola',
                    'master.tipe.kelola', 'master.rumah.kelola', 'master.va.kelola',
                    'master.sales.kelola', 'master.notaris.kelola', 'master.customer.kelola', 'lihat.semua',
                ])
                    <flux:sidebar.group :heading="__('Master Data')" icon="folder" expandable
                                        :expanded="request()->routeIs('master.*')">
                        @canany(['master.kelola', 'master.perusahaan.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="building-office-2" :href="route('master.perusahaan.index')"
                                               :current="request()->routeIs('master.perusahaan.*')" wire:navigate>
                                {{ __('Perusahaan') }}
                            </flux:sidebar.item>
                            <flux:sidebar.item icon="banknotes" :href="route('master.bank.index')"
                                               :current="request()->routeIs('master.bank.*')" wire:navigate>
                                {{ __('Bank') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.proyek.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="home-modern" :href="route('master.proyek.index')"
                                               :current="request()->routeIs('master.proyek.*')" wire:navigate>
                                {{ __('Proyek') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.tipe.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="cube" :href="route('master.tipe-rumah.index')"
                                               :current="request()->routeIs('master.tipe-rumah.*')" wire:navigate>
                                {{ __('Tipe Rumah') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.rumah.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="key" :href="route('master.rumah.index')"
                                               :current="request()->routeIs('master.rumah.*')" wire:navigate>
                                {{ __('Rumah') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.va.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="credit-card" :href="route('master.virtual-account.index')"
                                               :current="request()->routeIs('master.virtual-account.*')" wire:navigate>
                                {{ __('Virtual Account') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.sales.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="user-group" :href="route('master.sales.index')"
                                               :current="request()->routeIs('master.sales.*')" wire:navigate>
                                {{ __('Sales') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.notaris.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="identification" :href="route('master.notaris.index')"
                                               :current="request()->routeIs('master.notaris.*')" wire:navigate>
                                {{ __('Notaris') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.subcon.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="wrench" :href="route('master.subcon.index')"
                                               :current="request()->routeIs('master.subcon.*')" wire:navigate>
                                {{ __('Subcon') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.customer.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="users" :href="route('master.customer.index')"
                                               :current="request()->routeIs('master.customer.*')" wire:navigate>
                                {{ __('Customer') }}
                            </flux:sidebar.item>
                        @endcanany
                    </flux:sidebar.group>
                @endcanany

                @canany(['spr.lihat', 'master.kelola', 'master.customer.kelola', 'pembayaran.kelola', 'target.kelola', 'promo.kelola'])
                    <flux:sidebar.group :heading="__('Marketing')" icon="megaphone" expandable
                                        :expanded="request()->routeIs('marketing.*') || request()->routeIs('master.prospect-customer.*') || request()->routeIs('finance.tempel-materai.*')">
                        @canany(['master.kelola', 'master.customer.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="funnel" :href="route('master.prospect-customer.index')"
                                               :current="request()->routeIs('master.prospect-customer.*')" wire:navigate>
                                {{ __('Prospect Customer') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['target.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="flag" :href="route('marketing.target.index')"
                                               :current="request()->routeIs('marketing.target.*')" wire:navigate>
                                {{ __('Target / RAB') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['promo.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="ticket" :href="route('marketing.promo.index')"
                                               :current="request()->routeIs('marketing.promo.*')" wire:navigate>
                                {{ __('Promo Penjualan') }}
                            </flux:sidebar.item>
                        @endcanany
                        @can('spr.lihat')
                            <flux:sidebar.item icon="document-text" :href="route('marketing.spr.index')"
                                               :current="request()->routeIs('marketing.spr.*')" wire:navigate>
                                {{ __('SPR') }}
                            </flux:sidebar.item>
                        @endcan
                        @canany(['pembayaran.kelola', 'lihat.semua'])
                            @php
                                // Mengikuti proyek aktif, sama seperti halamannya.
                                $countMaterai = \App\Models\Master\Spr::query()
                                    ->whereHas('rumah', fn ($r) => $r->where('proyek_id', \App\Support\ProyekAktif::id() ?? 0))
                                    ->where('status', 'approved')
                                    ->whereNotNull('pm_approved_at')
                                    ->whereNotNull('konsumen_signed_at')
                                    ->whereNull('materai_stamped_at')
                                    ->count();
                            @endphp
                            <flux:sidebar.item icon="document-check" :href="route('finance.tempel-materai.index')"
                                               :current="request()->routeIs('finance.tempel-materai.*')"
                                               :badge="$countMaterai > 0 ? $countMaterai : null"
                                               badge-color="rose"
                                               wire:navigate>
                                {{ __('e-Materai') }}
                            </flux:sidebar.item>
                        @endcanany
                    </flux:sidebar.group>
                @endif

                @canany(['spr.approve', 'rencanaakad.mengetahui'])
                    @php
                        $countApprovePending = 0;
                        $pendingApprovalAkad = 0;
                        $user = auth()->user();

                        if ($user?->can('spr.approve')) {
                            $countApprovePending = \App\Models\Master\Spr::where('status', 'approved')
                                ->whereHas('rumah', fn ($r) => $r->where('proyek_id', \App\Support\ProyekAktif::id() ?? 0))
                                ->whereNull('pm_approved_at')
                                ->count();
                        }

                        if ($user?->can('rencanaakad.mengetahui')) {
                            // Jumlah rencana menunggu PM. Cache 60 detik supaya sidebar tidak
                            // hit query setiap halaman dimuat kalau volumenya nanti besar.
                            $pendingApprovalAkad = \Illuminate\Support\Facades\Cache::remember(
                                'sidebar:pending-approval-rencana-akad:'.(\App\Support\ProyekAktif::id() ?? 0),
                                60,
                                fn () => \App\Models\Master\RencanaAkad::query()
                                    ->where('proyek_id', \App\Support\ProyekAktif::id() ?? 0)
                                    ->where('status', 'diajukan')->count(),
                            );
                        }
                    @endphp
                    <flux:sidebar.group :heading="__('Approval')" icon="check-badge" expandable
                                        :expanded="request()->routeIs('approval.*') || request()->routeIs('pemberkasan.approval-rencana-akad.*')">
                        @can('spr.approve')
                            <flux:sidebar.item icon="clipboard-document-check" :href="route('approval.spr.index')"
                                               :current="request()->routeIs('approval.spr.*')"
                                               :badge="$countApprovePending > 0 ? $countApprovePending : null"
                                               badge-color="rose"
                                               wire:navigate>
                                {{ __('Persetujuan SPR') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('rencanaakad.mengetahui')
                            <flux:sidebar.item icon="calendar-days" :href="route('pemberkasan.approval-rencana-akad.index')"
                                               :current="request()->routeIs('pemberkasan.approval-rencana-akad.*')"
                                               :badge="$pendingApprovalAkad > 0 ? $pendingApprovalAkad : null"
                                               badge-color="violet"
                                               wire:navigate>
                                {{ __('Persetujuan Rencana Akad') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endcanany

                @canany(['pemberkasan.kelola', 'pemberkasan.lihat', 'rencanaakad.lihat', 'rencanaakad.kelola', 'rencanaakad.approve', 'master.bankkpr.kelola'])
                    {{-- Bank KPR ikut di sini, bukan di Master: yang memakainya
                         sehari-hari Admin KPR, dan tarifnya berubah mengikuti
                         kabar dari bank — bukan data yang diatur sekali di awal. --}}
                    <flux:sidebar.group :heading="__('Pemberkasan')" icon="folder-open" expandable
                                        :expanded="request()->routeIs('pemberkasan.*') || request()->routeIs('master.bank-kpr.*')">
                        @canany(['pemberkasan.kelola', 'pemberkasan.lihat'])
                            <flux:sidebar.item icon="clipboard-document-list" :href="route('pemberkasan.input.index')"
                                               :current="request()->routeIs('pemberkasan.input.*')" wire:navigate>
                                {{ __('Input Pemberkasan') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['rencanaakad.lihat', 'rencanaakad.kelola', 'rencanaakad.mengetahui', 'rencanaakad.approve'])
                            <flux:sidebar.item icon="calendar-days" :href="route('pemberkasan.rencana-akad.index')"
                                               :current="request()->routeIs('pemberkasan.rencana-akad.*')" wire:navigate>
                                {{ __('Rencana Akad') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.bankkpr.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="building-library" :href="route('master.bank-kpr.index')"
                                               :current="request()->routeIs('master.bank-kpr.*')" wire:navigate>
                                {{ __('Bank KPR') }}
                            </flux:sidebar.item>
                        @endcanany
                    </flux:sidebar.group>
                @endcanany

                @canany(['legal.lihat', 'legal.pengajuan.kelola', 'legal.sertifikat.kelola', 'legal.serahterima.kelola'])
                    <flux:sidebar.group :heading="__('Perizinan')" icon="document-check" expandable
                                        :expanded="request()->routeIs('perizinan.*')">
                        <flux:sidebar.item icon="clipboard-document-check" :href="route('perizinan.sertifikat.index')"
                                           :current="request()->routeIs('perizinan.sertifikat.*')" wire:navigate>
                            {{ __('Data Sertifikat') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>
                @endcanany

                @canany(['matrix.lihat', 'matrix.kelola'])
                    <flux:sidebar.group :heading="__('Matrix')" icon="table-cells" expandable
                                        :expanded="request()->routeIs('matrix.*')">
                        <flux:sidebar.item icon="chart-bar" :href="route('matrix.sistem')"
                                           :current="request()->routeIs('matrix.*')" wire:navigate>
                            {{ __('Laporan') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>
                @endcanany

                @canany(['teknik.rumah.lihat', 'teknik.bobot.kelola', 'teknik.spk.lihat'])
                    <flux:sidebar.group :heading="__('Teknik')" icon="wrench-screwdriver" expandable
                                        :expanded="request()->routeIs('teknik.*')">
                        @can('teknik.rumah.lihat')
                            <flux:sidebar.item icon="home-modern" :href="route('teknik.rumah.index')"
                                               :current="request()->routeIs('teknik.rumah.*')" wire:navigate>
                                {{ __('Data Rumah') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('teknik.rumah.update')
                            <flux:sidebar.item icon="arrow-up-tray" :href="route('teknik.unggah-progres')"
                                               :current="request()->routeIs('teknik.unggah-progres')" wire:navigate>
                                {{ __('Unggah Progres') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('teknik.spk.lihat')
                            @php
                                // Penyetuju melihat jumlah permintaan SPK yang menunggu keputusannya.
                                $spkMenunggu = auth()->user()->can('teknik.spk.setujui')
                                    ? \App\Models\Teknik\Spk::where('status', 'diajukan')->count() : 0;
                            @endphp
                            <flux:sidebar.item icon="clipboard-document-list" :href="route('teknik.spk.index')"
                                               :current="request()->routeIs('teknik.spk.*')" :badge="$spkMenunggu ?: null" wire:navigate>
                                {{ __('SPK') }}
                            </flux:sidebar.item>
                            <flux:sidebar.item icon="chart-bar" :href="route('teknik.rekap-mingguan')"
                                               :current="request()->routeIs('teknik.rekap-mingguan')" wire:navigate>
                                {{ __('Rekap Mingguan') }}
                            </flux:sidebar.item>
                            <flux:sidebar.item icon="squares-2x2" :href="route('teknik.progres-unit')"
                                               :current="request()->routeIs('teknik.progres-unit')" wire:navigate>
                                {{ __('Progres Semua Unit') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('teknik.bobot.kelola')
                            <flux:sidebar.item icon="scale" :href="route('teknik.bobot.index')"
                                               :current="request()->routeIs('teknik.bobot.*')" wire:navigate>
                                {{ __('Bobot Pekerjaan') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endcanany

                @canany(['pembelian.minta', 'pembelian.review', 'pembelian.anggaran', 'pembelian.po', 'pembelian.bayar', 'pembelian.terima', 'pembelian.lihat', 'master.supplier.kelola'])
                    @php
                        // PR yang sedang menunggu tindakan orang ini: review FAT atau persetujuan direktur.
                        $statusMenunggu = array_keys(array_filter([
                            'diajukan' => auth()->user()?->can('pembelian.review'),
                            'ditinjau' => auth()->user()?->can('pembelian.anggaran'),
                        ]));
                        $countPr = $statusMenunggu ? \App\Models\Master\PermintaanPembelian::whereIn('status', $statusMenunggu)->count() : 0;
                    @endphp
                    <flux:sidebar.group :heading="__('Pembelian')" icon="shopping-cart" expandable
                                        :expanded="request()->routeIs('pembelian.*') || request()->routeIs('master.supplier.*')">
                        @canany(['pembelian.minta', 'pembelian.review', 'pembelian.anggaran', 'pembelian.po', 'pembelian.lihat'])
                            <flux:sidebar.item icon="clipboard-document-list" :href="route('pembelian.permintaan.index')"
                                               :current="request()->routeIs('pembelian.permintaan.*')"
                                               :badge="$countPr > 0 ? $countPr : null" badge-color="violet" wire:navigate>
                                {{ __('Permintaan (PR)') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['pembelian.po', 'pembelian.bayar', 'pembelian.terima', 'pembelian.lihat'])
                            <flux:sidebar.item icon="document-text" :href="route('pembelian.po.index')"
                                               :current="request()->routeIs('pembelian.po.*')" wire:navigate>
                                {{ __('Pembelian (PO)') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['pembelian.review', 'pembelian.anggaran', 'pembelian.po', 'pembelian.bayar', 'pembelian.lihat'])
                            <flux:sidebar.item icon="chart-bar" :href="route('pembelian.laporan')"
                                               :current="request()->routeIs('pembelian.laporan')" wire:navigate>
                                {{ __('Laporan') }}
                            </flux:sidebar.item>
                        @endcanany
                        @canany(['master.kelola', 'master.supplier.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="building-storefront" :href="route('master.supplier.index')"
                                               :current="request()->routeIs('master.supplier.*')" wire:navigate>
                                {{ __('Supplier') }}
                            </flux:sidebar.item>
                        @endcanany
                        @can('pembelian.anggaran')
                            <flux:sidebar.item icon="cog-6-tooth" :href="route('pembelian.pengaturan')"
                                               :current="request()->routeIs('pembelian.pengaturan')" wire:navigate>
                                {{ __('Pengaturan') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endcanany

                @canany(['pembayaran.kelola', 'lihat.semua'])
                    @php
                        $countUtj = \App\Models\Master\Spr::where('status', 'submitted')
                            ->whereHas('rumah', fn ($r) => $r->where('proyek_id', \App\Support\ProyekAktif::id() ?? 0))
                            ->count();
                    @endphp
                    <flux:sidebar.group :heading="__('Transaksi Penerimaan')" icon="banknotes" expandable
                                        :expanded="request()->routeIs('finance.penerimaan-konsumen.*')">
                        <flux:sidebar.item icon="inbox-arrow-down" :href="route('finance.penerimaan-konsumen.index')"
                                           :current="request()->routeIs('finance.penerimaan-konsumen.*')"
                                           :badge="$countUtj > 0 ? $countUtj : null"
                                           badge-color="rose"
                                           wire:navigate>
                            {{ __('Penerimaan Konsumen') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>
                @endcanany

                @if (auth()->user()?->can('jurnal.umum.kelola')
                    || auth()->user()?->can('jurnal.bank.kelola')
                    || auth()->user()?->can('jurnal.kaskecil.kelola')
                    || auth()->user()?->can('bukubesar.lihat')
                    || auth()->user()?->can('kasbank.lihat')
                    || auth()->user()?->can('labarugi.lihat')
                    || auth()->user()?->can('neraca.lihat')
                    || auth()->user()?->can('neracasaldo.lihat')
                    || auth()->user()?->can('neracalajur.lihat')
                    || auth()->user()?->can('aruskas.lihat')
                    || auth()->user()?->can('aktivatetap.lihat')
                    || auth()->user()?->can('master.kelola')
                    || auth()->user()?->can('master.coa.kelola')
                    || auth()->user()?->can('lihat.semua'))
                    <flux:sidebar.group :heading="__('Akunting')" icon="calculator" expandable
                                        :expanded="request()->routeIs('akunting.*') || request()->routeIs('master.coa.*')">
                        @canany(['master.kelola', 'master.coa.kelola', 'lihat.semua'])
                            <flux:sidebar.item icon="calculator" :href="route('master.coa.index')"
                                               :current="request()->routeIs('master.coa.*')" wire:navigate>
                                {{ __('COA') }}
                            </flux:sidebar.item>
                        @endcanany
                        @if (auth()->user()?->can('jurnal.umum.kelola')
                            || auth()->user()?->can('jurnal.bank.kelola')
                            || auth()->user()?->can('jurnal.kaskecil.kelola'))
                            <flux:sidebar.item icon="pencil-square" :href="route('akunting.input-jurnal.index')"
                                               :current="request()->routeIs('akunting.input-jurnal.*') || request()->routeIs('akunting.jurnal-umum.*') || request()->routeIs('akunting.jurnal-bank.*') || request()->routeIs('akunting.jurnal-kaskecil.*')"
                                               wire:navigate>
                                {{ __('Input Jurnal') }}
                            </flux:sidebar.item>
                        @endif
                        {{-- Mode lihat (Advisor): Jurnal Umum langsung, tanpa halaman Input Jurnal. --}}
                        @if (\App\Support\ModeLihat::aktif())
                            <flux:sidebar.item icon="document-text" :href="route('akunting.jurnal-umum.index')"
                                               :current="request()->routeIs('akunting.jurnal-umum.*')" wire:navigate>
                                {{ __('Jurnal Umum') }}
                            </flux:sidebar.item>
                        @endif
                        @can('bukubesar.lihat')
                            <flux:sidebar.item icon="book-open" :href="route('akunting.buku-besar.index')"
                                               :current="request()->routeIs('akunting.buku-besar.*')" wire:navigate>
                                {{ __('Buku Besar') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('kasbank.lihat')
                            <flux:sidebar.item icon="banknotes" :href="route('akunting.kas-bank.index')"
                                               :current="request()->routeIs('akunting.kas-bank.*')" wire:navigate>
                                {{ __('Kas & Bank') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('labarugi.lihat')
                            {{-- Versi tahunan jadi tab di dalam halaman ini, bukan menu sendiri --}}
                            <flux:sidebar.item icon="chart-bar-square" :href="route('akunting.laba-rugi.index')"
                                               :current="request()->routeIs('akunting.laba-rugi*')" wire:navigate>
                                {{ __('Laba Rugi') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('neraca.lihat')
                            <flux:sidebar.item icon="scale" :href="route('akunting.neraca.index')"
                                               :current="request()->routeIs('akunting.neraca.*')" wire:navigate>
                                {{ __('Neraca') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('neracasaldo.lihat')
                            <flux:sidebar.item icon="table-cells" :href="route('akunting.neraca-saldo.index')"
                                               :current="request()->routeIs('akunting.neraca-saldo.*')" wire:navigate>
                                {{ __('Neraca Saldo') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('neracalajur.lihat')
                            <flux:sidebar.item icon="squares-2x2" :href="route('akunting.neraca-lajur.index')"
                                               :current="request()->routeIs('akunting.neraca-lajur.*')" wire:navigate>
                                {{ __('Neraca Lajur') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('aruskas.lihat')
                            <flux:sidebar.item icon="banknotes" :href="route('akunting.arus-kas.index')"
                                               :current="request()->routeIs('akunting.arus-kas.*')" wire:navigate>
                                {{ __('Arus Kas') }}
                            </flux:sidebar.item>
                        @endcan
                        @can('aktivatetap.lihat')
                            <flux:sidebar.item icon="building-office" :href="route('akunting.aktiva-tetap.index')"
                                               :current="request()->routeIs('akunting.aktiva-tetap.*')" wire:navigate>
                                {{ __('Aktiva Tetap') }}
                            </flux:sidebar.item>
                        @endcan
                    </flux:sidebar.group>
                @endif

                @can('laporan.lihat')
                    @php $activeCat = request()->query('c', 'penjualan'); @endphp
                    <flux:sidebar.group :heading="__('Laporan')" icon="chart-bar" expandable
                                        :expanded="request()->routeIs('laporan.*')">
                        <flux:sidebar.item icon="chart-bar" :href="route('laporan.index', ['c' => 'penjualan'])"
                                           :current="request()->routeIs('laporan.*') && $activeCat === 'penjualan'"
                                           wire:navigate>
                            {{ __('Penjualan') }}
                        </flux:sidebar.item>
                        <flux:sidebar.item icon="banknotes" :href="route('laporan.index', ['c' => 'keuangan'])"
                                           :current="request()->routeIs('laporan.*') && $activeCat === 'keuangan'"
                                           wire:navigate>
                            {{ __('Keuangan') }}
                        </flux:sidebar.item>
                    </flux:sidebar.group>

                @endcan

                @canany(['monitoring.lihat', 'log.lihat'])
                    <flux:sidebar.item icon="radio" :href="route('monitoring.index')"
                                       :current="request()->routeIs('monitoring.*')" wire:navigate>
                        {{ __('Monitoring') }}
                    </flux:sidebar.item>
                @endcanany

                @can('user.kelola')
                    <flux:sidebar.item icon="shield-check" :href="route('user-akses.index')"
                                       :current="request()->routeIs('user-akses.index')" wire:navigate>
                        {{ __('User Akses') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="bell-alert" :href="route('user-akses.notifikasi')"
                                       :current="request()->routeIs('user-akses.notifikasi')" wire:navigate>
                        {{ __('Notifikasi') }}
                    </flux:sidebar.item>
                @endcan
            </flux:sidebar.nav>

            <flux:spacer />

            @if (\App\Support\Panduan::untuk(auth()->user()) !== [])
                {{-- Angka = panduan modulnya yang belum dikonfirmasi sudah dibaca (versi terbaru). --}}
                @php $panduanBelumDibaca = \App\Support\Panduan::jumlahBelumDibaca(auth()->user()); @endphp
                <flux:sidebar.nav>
                    <flux:sidebar.item icon="book-open" :href="route('panduan.index')"
                                       :current="request()->routeIs('panduan.*')"
                                       :badge="$panduanBelumDibaca > 0 ? $panduanBelumDibaca : null" badge-color="amber" wire:navigate>
                        {{ __('Panduan') }}
                    </flux:sidebar.item>
                </flux:sidebar.nav>
            @endif

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        {{-- Pojok kanan atas (desktop): proyek aktif + lonceng. Proyek di sini tetap terlihat walau
             sidebar diciutkan (28 Des 2026; dulu di dalam sidebar dan ikut hilang). --}}
        @if ($bolehPilihProyek || $punyaLonceng)
            <div class="pointer-events-none fixed right-4 top-3 z-40 hidden items-center gap-2 lg:flex">
                @if ($bolehPilihProyek)
                    <div class="pointer-events-auto"><livewire:active-proyek tempat="atas" /></div>
                @endif
                @if ($punyaLonceng)
                    <div class="pointer-events-auto rounded-full border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                        <livewire:notification-bell />
                    </div>
                @endif
            </div>
        @endif

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            @if ($bolehPilihProyek)
                <livewire:active-proyek tempat="hp" />
            @endif

            <flux:spacer />

            @if ($punyaLonceng)
                <livewire:notification-bell />
            @endif

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @include('partials.gulir-tempel')
        @fluxScripts
    </body>
</html>
