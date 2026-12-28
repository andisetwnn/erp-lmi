<?php

use App\Models\Master\Perusahaan;
use App\Models\NotifikasiPerangkat;
use App\Services\PushNotifikasiService;
use App\Support\BusinessActivityLogger;
use App\Support\Notifikasi;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;
use Spatie\Activitylog\Models\Activity;

new class extends Component
{
    public int $lastReadId = 0;

    public array $latestActivities = [];

    public int $unreadCount = 0;

    /** Saklar utama di Pengaturan Notifikasi sedang mati. */
    public bool $hpDimatikan = false;

    /**
     * Kejadian yang masuk lonceng user ini — diatur per peran di User Akses ›
     * Notifikasi (22 Des 2026), dulu tertanam di kode menurut izin.
     */
    private function relevantEvents(): array
    {
        return Notifikasi::kejadianUntuk(Auth::user()) ?: ['__none__'];
    }

    /**
     * Event yang butuh action user (per role) — highlight visual + prioritas.
     * Selain daftar ini = "informational" (FYI, tidak butuh action).
     */
    private function actionableEvents(): array
    {
        $user = Auth::user();

        return match (true) {
            $user?->hasRole('project-manager') => ['utj.verified'],           // UTJ verified → PM approve
            $user?->hasAnyRole(['finance', 'staf-keuangan']) => ['spr.submitted', 'konsumen.signed'], // baru → UTJ, TTD → materai
            $user?->hasRole('admin-kpr') => ['materai.stamped'],       // materai final → lanjut KPR pipeline
            default => [],                        // Direktur & super-admin: read-only observer
        };
    }

    private function baseQuery()
    {
        return Activity::query()
            ->whereIn('event', $this->relevantEvents())
            // Status unit yang berubah karena booking/SPR sudah terwakili event transaksinya;
            // yang perlu sampai ke lonceng hanya perubahan tangan di Master Rumah.
            ->where(fn ($q) => $q->where('event', '!=', 'unit.status_changed')->orWhere('properties->sumber', 'manual'));
    }

    public function kunciPublik(): string
    {
        return app(PushNotifikasiService::class)->kunciPublik();
    }

    /** Perangkat ini sudah terdaftar untuk user ini? Ditanyakan saat lonceng dimuat. */
    public function periksaPerangkat(string $endpoint): bool
    {
        $hash = NotifikasiPerangkat::hashDari($endpoint);
        $ada = NotifikasiPerangkat::where('endpoint_hash', $hash)->where('user_id', Auth::id())->exists();

        if ($ada) {
            session(['notifikasi_perangkat' => $hash]);
        }

        return $ada;
    }

    /**
     * Langganan push dari peramban disimpan, lalu langsung dikirimi notifikasi
     * percobaan supaya pengguna tahu bunyinya sudah masuk.
     *
     * @return array{ok: bool, pesan: string}
     */
    public function aktifkanPerangkat(array $langganan): array
    {
        abort_unless(Notifikasi::punyaLonceng(Auth::user()), 403);

        $v = Validator::make($langganan, [
            'endpoint' => ['required', 'string', 'starts_with:https://', 'max:2000'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);
        if ($v->fails()) {
            return ['ok' => false, 'pesan' => 'Data langganan dari peramban tidak lengkap. Coba lagi.'];
        }

        $hash = NotifikasiPerangkat::hashDari($langganan['endpoint']);
        $perangkat = NotifikasiPerangkat::updateOrCreate(['endpoint_hash' => $hash], [
            'user_id' => Auth::id(),
            'endpoint' => $langganan['endpoint'],
            'kunci_p256dh' => $langganan['keys']['p256dh'],
            'kunci_auth' => $langganan['keys']['auth'],
            'perangkat' => Notifikasi::namaPerangkat(request()->userAgent()),
            'galat' => null,
        ]);
        session(['notifikasi_perangkat' => $hash]);

        $hasil = app(PushNotifikasiService::class)->kirimPercobaan($perangkat);

        return $hasil['ok']
            ? ['ok' => true, 'pesan' => 'Notifikasi aktif. Percobaan sudah dikirim — seharusnya HP berbunyi sekarang.']
            : $hasil;
    }

    /** @return array{ok: bool, pesan: string} */
    public function cobaPerangkat(string $endpoint): array
    {
        $perangkat = NotifikasiPerangkat::where('endpoint_hash', NotifikasiPerangkat::hashDari($endpoint))
            ->where('user_id', Auth::id())
            ->first();

        return $perangkat
            ? app(PushNotifikasiService::class)->kirimPercobaan($perangkat)
            : ['ok' => false, 'pesan' => 'Perangkat ini belum aktif.'];
    }

    public function matikanPerangkat(string $endpoint): void
    {
        NotifikasiPerangkat::where('endpoint_hash', NotifikasiPerangkat::hashDari($endpoint))
            ->where('user_id', Auth::id())
            ->delete();
        session()->forget('notifikasi_perangkat');
    }

    public function mount(): void
    {
        $this->hpDimatikan = ! (Perusahaan::query()->value('notif_hp_aktif') ?? true);

        // Baseline session key per user role — supaya PM & Keuangan tidak bercampur
        $key = 'notif_last_read_id:'.(Auth::id() ?? 'guest');
        $this->lastReadId = (int) session($key, 0);
        if ($this->lastReadId === 0) {
            $this->lastReadId = (int) $this->baseQuery()->max('id');
            session([$key => $this->lastReadId]);
        }

        $this->refresh();
    }

    public function refresh(): void
    {
        $this->unreadCount = (int) $this->baseQuery()
            ->where('id', '>', $this->lastReadId)
            ->count();

        $actionable = $this->actionableEvents();

        $rows = $this->baseQuery()
            ->orderByDesc('id')
            ->limit(10)
            ->get(['id', 'log_name', 'event', 'description', 'created_at', 'subject_id', 'subject_type']);

        $this->latestActivities = $rows->map(fn ($a) => [
            'id' => $a->id,
            'log_name' => $a->log_name,
            'event' => $a->event,
            'event_label' => BusinessActivityLogger::labelFor($a->event),
            'description' => BusinessActivityLogger::shortenDesc($a->description),
            'ago' => optional($a->created_at)->diffForHumans() ?? '—',
            'created_at' => optional($a->created_at)->format('d M Y H:i'),
            'is_unread' => $a->id > $this->lastReadId,
            'is_actionable' => in_array($a->event, $actionable, true),
        ])->toArray();
    }

    public function markAllRead(): void
    {
        $latest = (int) $this->baseQuery()->max('id');
        $this->lastReadId = $latest;
        session(['notif_last_read_id:'.(Auth::id() ?? 'guest') => $latest]);
        $this->unreadCount = 0;
        $this->refresh();
    }
}; ?>

<div x-data="{ open: false }" @click.outside="open = false" class="relative"
     wire:poll.30s="refresh">
    <script>
        // Notifikasi di perangkat ini (22 Des 2026): izin peramban → langganan push →
        // didaftarkan ke ERP. Lonceng tampil dua kali (layar lebar dan HP), jadi
        // didefinisikan sekali saja.
        window.notifikasiHp ??= () => ({
            status: 'memuat',
            pesan: '',
            berhasil: false,
            sibuk: false,

            async mulai() {
                if (! ('serviceWorker' in navigator) || ! ('PushManager' in window) || ! ('Notification' in window)) {
                    this.status = 'tidak-didukung';
                    return;
                }
                if (Notification.permission === 'denied') {
                    this.status = 'diblokir';
                    return;
                }
                try {
                    const sub = await (await this.pendaftaran()).pushManager.getSubscription();
                    this.status = sub && await this.$wire.periksaPerangkat(sub.endpoint) ? 'aktif' : 'mati';
                } catch (e) {
                    this.status = 'mati';
                }
            },

            // Service worker didaftarkan saat halaman selesai dimuat (partials/erp-head).
            pendaftaran() {
                return Promise.race([
                    navigator.serviceWorker.ready,
                    new Promise((_, gagal) => setTimeout(() => gagal(new Error('Service worker belum siap — muat ulang halaman.')), 10000)),
                ]);
            },

            petunjukTakDidukung() {
                const ios = /iPhone|iPad/.test(navigator.userAgent);
                return ios
                    ? 'Di iPhone/iPad: pasang ERP ke Layar Utama dulu (tombol Bagikan › Tambahkan ke Layar Utama), buka ERP dari ikonnya, lalu aktifkan di sini. Perlu iOS 16.4 atau lebih baru.'
                    : 'Peramban ini tidak mendukung notifikasi. Pakai Chrome, atau pasang ERP sebagai aplikasi.';
            },

            kunciBiner(teks) {
                const b64 = (teks + '='.repeat((4 - teks.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/');
                return Uint8Array.from(atob(b64), (c) => c.charCodeAt(0));
            },

            hasil(h) {
                this.berhasil = !! h?.ok;
                this.pesan = h?.pesan ?? '';
            },

            async aktifkan() {
                this.sibuk = true;
                this.pesan = '';
                try {
                    const izin = await Notification.requestPermission();
                    if (izin !== 'granted') {
                        this.status = izin === 'denied' ? 'diblokir' : 'mati';
                        return;
                    }
                    const kunci = this.kunciBiner(await this.$wire.kunciPublik());
                    const pushManager = (await this.pendaftaran()).pushManager;
                    let sub = await pushManager.getSubscription();
                    // Langganan lama dengan kunci berbeda harus dilepas dulu.
                    const lama = sub?.options?.applicationServerKey;
                    if (sub && (! lama || new Uint8Array(lama).join() !== kunci.join())) {
                        await sub.unsubscribe();
                        sub = null;
                    }
                    sub ??= await pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: kunci });
                    const h = await this.$wire.aktifkanPerangkat(sub.toJSON());
                    this.status = 'aktif';
                    this.hasil(h);
                } catch (e) {
                    this.hasil({ ok: false, pesan: 'Gagal mengaktifkan: ' + (e?.message ?? e) });
                } finally {
                    this.sibuk = false;
                }
            },

            async coba() {
                this.sibuk = true;
                try {
                    const sub = await (await this.pendaftaran()).pushManager.getSubscription();
                    this.hasil(sub ? await this.$wire.cobaPerangkat(sub.endpoint) : { ok: false, pesan: 'Perangkat ini belum aktif.' });
                } finally {
                    this.sibuk = false;
                }
            },

            async matikan() {
                this.sibuk = true;
                try {
                    const sub = await (await this.pendaftaran()).pushManager.getSubscription();
                    if (sub) {
                        await this.$wire.matikanPerangkat(sub.endpoint);
                        await sub.unsubscribe();
                    }
                    this.status = 'mati';
                    this.hasil({ ok: true, pesan: 'Notifikasi di perangkat ini dimatikan.' });
                } finally {
                    this.sibuk = false;
                }
            },
        });
    </script>
    <button type="button" @click="open = !open"
            class="relative inline-flex size-9 items-center justify-center rounded-lg text-zinc-600 transition hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800"
            aria-label="Notifikasi">
        <flux:icon.bell class="size-5" />
        @if ($unreadCount > 0)
            <span class="absolute -right-0.5 -top-0.5 inline-flex min-h-4 min-w-4 items-center justify-center rounded-full bg-rose-600 px-1 text-[9px] font-bold text-white ring-2 ring-white dark:ring-zinc-900">
                {{ $unreadCount > 99 ? '99+' : $unreadCount }}
            </span>
        @endif
    </button>

    {{-- Dropdown --}}
    <div x-show="open" x-cloak
         x-transition:enter="transition ease-out duration-150"
         x-transition:enter-start="opacity-0 -translate-y-1"
         x-transition:enter-end="opacity-100 translate-y-0"
         x-transition:leave="transition ease-in duration-100"
         x-transition:leave-start="opacity-100 translate-y-0"
         x-transition:leave-end="opacity-0 -translate-y-1"
         class="fixed inset-x-3 top-14 z-50 overflow-hidden rounded-xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:mt-2 sm:w-80 border border-zinc-200 bg-white shadow-lg dark:border-zinc-700 dark:bg-zinc-900">

        <div class="flex items-center justify-between border-b border-zinc-100 px-4 py-2.5 dark:border-zinc-800">
            <div class="flex items-center gap-2">
                <flux:icon.bell class="size-4 text-zinc-600 dark:text-zinc-400" />
                <div class="text-sm font-bold text-zinc-900 dark:text-white">Notifikasi</div>
            </div>
            @if ($unreadCount > 0)
                <button type="button" wire:click="markAllRead"
                        class="text-[10px] font-semibold text-emerald-600 hover:text-emerald-700 dark:text-emerald-400">
                    Tandai dibaca
                </button>
            @endif
        </div>

        <div class="max-h-96 overflow-y-auto">
            @forelse ($latestActivities as $act)
                @php
                    $catColor = match ($act['log_name']) {
                        'penjualan' => 'bg-emerald-500',
                        'keuangan'  => 'bg-amber-500',
                        'unit'      => 'bg-indigo-500',
                        default     => 'bg-zinc-400',
                    };
                @endphp
                <div @class([
                    'flex gap-3 border-b border-zinc-100 px-4 py-2.5 dark:border-zinc-800/50',
                    'border-l-2 border-l-rose-500 bg-rose-50/50 dark:bg-rose-950/10' => $act['is_actionable'] && $act['is_unread'],
                    'bg-amber-50/30 dark:bg-amber-950/10' => $act['is_unread'] && ! $act['is_actionable'],
                    'hover:bg-zinc-50 dark:hover:bg-zinc-800/40' => ! $act['is_unread'],
                ])>
                    <div class="mt-1 shrink-0">
                        <span class="inline-flex size-2 rounded-full {{ $catColor }}"></span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <div @class([
                            'truncate text-xs',
                            'font-bold text-rose-900 dark:text-rose-200' => $act['is_actionable'] && $act['is_unread'],
                            'font-semibold text-zinc-900 dark:text-white' => ! ($act['is_actionable'] && $act['is_unread']),
                        ])>
                            @if ($act['is_actionable'] && $act['is_unread'])
                                <span class="mr-1 inline-flex items-center rounded bg-rose-600 px-1 py-0.5 text-[8px] font-bold uppercase tracking-wider text-white">
                                    Butuh Aksi
                                </span>
                            @endif
                            {{ $act['description'] }}
                        </div>
                        <div class="mt-0.5 flex items-center gap-2 text-[10px] text-zinc-500">
                            <span class="font-semibold" title="{{ $act['event'] }}">{{ $act['event_label'] }}</span>
                            <span>·</span>
                            <span title="{{ $act['created_at'] }}">{{ $act['ago'] }}</span>
                        </div>
                    </div>
                </div>
            @empty
                <div class="p-8 text-center">
                    <flux:icon.inbox class="mx-auto size-8 text-zinc-300" />
                    <p class="mt-2 text-xs text-zinc-500">Belum ada notifikasi</p>
                </div>
            @endforelse
        </div>

        {{-- ===== NOTIFIKASI DI PERANGKAT INI ===== --}}
        <div wire:ignore x-data="notifikasiHp()" x-init="mulai()"
             class="border-t border-zinc-100 px-4 py-3 text-xs dark:border-zinc-800">
            @if ($hpDimatikan)
                <p class="mb-2 rounded-md bg-amber-50 px-2 py-1.5 text-[11px] text-amber-800 dark:bg-amber-950/30 dark:text-amber-300">
                    Notifikasi ke HP sedang dimatikan Super Admin. Lonceng tetap berjalan.
                </p>
            @endif
            <div class="flex items-center gap-2">
                <flux:icon.device-phone-mobile class="size-4 shrink-0 text-zinc-500" />
                <span class="min-w-0 flex-1 font-semibold text-zinc-800 dark:text-zinc-200"
                      x-text="status === 'aktif' ? 'Notifikasi aktif di perangkat ini' : 'Notifikasi di perangkat ini'"></span>
                <span x-show="status === 'aktif'" x-cloak class="inline-flex size-2 rounded-full bg-emerald-500"></span>
            </div>

            <p x-show="status === 'tidak-didukung'" x-cloak class="mt-1.5 text-[11px] leading-relaxed text-zinc-500" x-text="petunjukTakDidukung()"></p>
            <p x-show="status === 'diblokir'" x-cloak class="mt-1.5 text-[11px] leading-relaxed text-zinc-500">
                Izin notifikasi untuk ERP diblokir di perangkat ini. Buka pengaturan situs (ikon gembok di samping alamat) atau Setelan › Aplikasi › ERP LMI › Notifikasi, izinkan, lalu muat ulang.
            </p>
            <p x-show="status === 'mati'" x-cloak class="mt-1 text-[11px] leading-relaxed text-zinc-500">
                HP ikut berbunyi saat ada notifikasi baru, walau ERP sedang ditutup.
            </p>

            <div class="mt-2 flex flex-wrap gap-2">
                <button type="button" x-show="status === 'mati'" x-cloak @click="aktifkan()" :disabled="sibuk"
                        class="inline-flex items-center gap-1.5 rounded-md bg-zinc-900 px-2.5 py-1.5 text-[11px] font-semibold text-white hover:bg-zinc-700 disabled:opacity-50 dark:bg-white dark:text-zinc-900">
                    <flux:icon.bell-alert class="size-3.5" />
                    <span x-text="sibuk ? 'Mengaktifkan…' : 'Aktifkan notifikasi'"></span>
                </button>
                <button type="button" x-show="status === 'aktif'" x-cloak @click="coba()" :disabled="sibuk"
                        class="inline-flex items-center gap-1.5 rounded-md border border-zinc-200 px-2.5 py-1.5 text-[11px] font-semibold text-zinc-700 hover:bg-zinc-50 disabled:opacity-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">
                    <span x-text="sibuk ? 'Mengirim…' : 'Kirim percobaan'"></span>
                </button>
                <button type="button" x-show="status === 'aktif'" x-cloak @click="matikan()" :disabled="sibuk"
                        class="inline-flex items-center rounded-md px-2 py-1.5 text-[11px] font-semibold text-zinc-500 hover:text-rose-600 disabled:opacity-50">
                    Matikan
                </button>
            </div>
            <p x-show="pesan" x-cloak class="mt-2 text-[11px] leading-relaxed" :class="berhasil ? 'text-emerald-700 dark:text-emerald-400' : 'text-rose-700 dark:text-rose-400'" x-text="pesan"></p>
        </div>

        {{-- Keuangan menerima lonceng tanpa izin membuka halaman Monitoring. --}}
        @canany(['monitoring.lihat', 'log.lihat'])
            <a href="{{ route('monitoring.index') }}" wire:navigate
               class="flex items-center justify-center gap-1.5 border-t border-zinc-100 bg-zinc-50 py-2 text-[11px] font-semibold text-zinc-700 hover:bg-zinc-100 dark:border-zinc-800 dark:bg-zinc-800/50 dark:text-zinc-300 dark:hover:bg-zinc-800">
                Lihat semua di Monitoring
                <flux:icon.arrow-right class="size-3" />
            </a>
        @endcanany
    </div>
</div>
