<?php

use App\Models\Master\Perusahaan;
use App\Models\NotifikasiAturan;
use App\Models\NotifikasiPerangkat;
use App\Models\User;
use App\Services\PushNotifikasiService;
use App\Support\BusinessActivityLogger;
use App\Support\Notifikasi;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Spatie\Permission\Models\Role;

/**
 * Pengaturan Notifikasi (22 Des 2026) — permintaan: notifikasi berbunyi di HP seperti
 * aplikasi, dan Super Admin bisa mengatur siapa menerima apa. Satu aturan berlaku
 * untuk lonceng dan HP sekaligus; ditambah saklar utama, jam tenang, serta daftar
 * HP yang sudah aktif lengkap dengan kirim percobaan.
 */
new #[Title('Pengaturan Notifikasi')] class extends Component
{
    #[Url(as: 'peran')]
    public string $peran = '';

    /** @var list<string> kejadian yang dicentang untuk peran terpilih */
    public array $pilihan = [];

    public bool $hpAktif = true;

    public bool $jamTenang = false;

    public string $jamMulai = '21:00';

    public string $jamSelesai = '07:00';

    public function mount(): void
    {
        $this->izinkan();

        $setelan = Perusahaan::query()->first();
        $this->hpAktif = $setelan?->notif_hp_aktif ?? true;
        $this->jamTenang = (bool) ($setelan?->notif_jam_tenang_mulai && $setelan?->notif_jam_tenang_selesai);
        if ($this->jamTenang) {
            $this->jamMulai = substr($setelan->notif_jam_tenang_mulai, 0, 5);
            $this->jamSelesai = substr($setelan->notif_jam_tenang_selesai, 0, 5);
        }

        $peran = $this->daftarPeran();
        if (! $peran->contains('name', $this->peran)) {
            $this->peran = $peran->firstWhere('name', 'direktur')?->name ?? $peran->first()?->name ?? '';
        }
        $this->muatPilihan();
    }

    private function izinkan(): void
    {
        abort_unless(Auth::user()?->can('user.kelola'), 403);
    }

    private function daftarPeran()
    {
        return Role::where('guard_name', 'web')->withCount('users')->orderBy('id')->get();
    }

    private function peranTerpilih(): Role
    {
        return Role::where('guard_name', 'web')->where('name', $this->peran)->firstOrFail();
    }

    private function muatPilihan(): void
    {
        $role = Role::where('guard_name', 'web')->where('name', $this->peran)->first();
        $this->pilihan = $role ? NotifikasiAturan::where('role_id', $role->id)->orderBy('event')->pluck('event')->all() : [];
    }

    public function updatedPeran(): void
    {
        $this->muatPilihan();
    }

    /** Centang di layar → aturan peran terpilih, langsung tersimpan. */
    public function updatedPilihan(): void
    {
        $this->izinkan();
        $role = $this->peranTerpilih();
        $dikenal = array_merge(...array_values(array_map('array_keys', Notifikasi::katalog())));
        $baru = array_values(array_intersect($dikenal, array_map('strval', $this->pilihan)));
        $lama = NotifikasiAturan::where('role_id', $role->id)->pluck('event')->all();

        $tambah = array_values(array_diff($baru, $lama));
        $buang = array_values(array_diff($lama, $baru));

        foreach ($tambah as $kode) {
            NotifikasiAturan::create(['role_id' => $role->id, 'event' => $kode]);
        }
        if ($buang) {
            NotifikasiAturan::where('role_id', $role->id)->whereIn('event', $buang)->delete();
            Notifikasi::lupakan();
        }

        $this->pilihan = $baru;

        if ($tambah || $buang) {
            $nama = fn (array $kode) => implode(', ', array_map([BusinessActivityLogger::class, 'labelFor'], $kode));
            BusinessActivityLogger::akses('notifikasi.diubah', trim(
                'Notifikasi '.$this->labelPeran($role->name).':'
                .($tambah ? ' dinyalakan '.$nama($tambah).';' : '')
                .($buang ? ' dimatikan '.$nama($buang).';' : ''),
                ';'
            ), ['peran' => $role->name, 'dinyalakan' => $tambah, 'dimatikan' => $buang], $role);
        }
    }

    public function aturKelompok(string $kelompok, bool $nyala): void
    {
        $kode = array_keys(Notifikasi::katalog()[$kelompok] ?? []);
        $this->pilihan = $nyala
            ? array_values(array_unique([...$this->pilihan, ...$kode]))
            : array_values(array_diff($this->pilihan, $kode));
        $this->updatedPilihan();
    }

    public function updatedHpAktif(bool $nyala): void
    {
        $this->izinkan();
        Perusahaan::query()->firstOrFail()->update(['notif_hp_aktif' => $nyala, 'updated_by_user_id' => Auth::id()]);
        BusinessActivityLogger::akses('notifikasi.diubah', 'Notifikasi ke HP '.($nyala ? 'dinyalakan' : 'dimatikan'), ['hp_aktif' => $nyala]);

        Flux::toast(variant: 'success', text: $nyala
            ? 'Notifikasi ke HP dinyalakan.'
            : 'Notifikasi ke HP dimatikan. Lonceng tetap berjalan.');
    }

    public function updatedJamTenang(): void
    {
        $this->simpanJamTenang();
    }

    public function simpanJamTenang(): void
    {
        $this->izinkan();

        if ($this->jamTenang) {
            $this->jamMulai = substr($this->jamMulai, 0, 5);
            $this->jamSelesai = substr($this->jamSelesai, 0, 5);
            $this->validate([
                'jamMulai' => ['required', 'date_format:H:i'],
                'jamSelesai' => ['required', 'date_format:H:i', 'different:jamMulai'],
            ], [], ['jamMulai' => 'jam mulai', 'jamSelesai' => 'jam selesai']);
        }

        Perusahaan::query()->firstOrFail()->update([
            'notif_jam_tenang_mulai' => $this->jamTenang ? $this->jamMulai : null,
            'notif_jam_tenang_selesai' => $this->jamTenang ? $this->jamSelesai : null,
            'updated_by_user_id' => Auth::id(),
        ]);

        $teks = $this->jamTenang
            ? 'Jam tenang '.str_replace(':', '.', $this->jamMulai).'–'.str_replace(':', '.', $this->jamSelesai)
            : 'Jam tenang dimatikan';
        BusinessActivityLogger::akses('notifikasi.diubah', $teks, [
            'jam_tenang' => $this->jamTenang ? [$this->jamMulai, $this->jamSelesai] : null,
        ]);

        Flux::toast(variant: 'success', text: $teks.'.');
    }

    public function cobaPerangkat(int $id): void
    {
        $this->izinkan();
        $hasil = app(PushNotifikasiService::class)->kirimPercobaan(NotifikasiPerangkat::findOrFail($id));

        Flux::toast(variant: $hasil['ok'] ? 'success' : 'danger', text: $hasil['pesan']);
    }

    public function hapusPerangkat(int $id): void
    {
        $this->izinkan();
        $perangkat = NotifikasiPerangkat::with('user')->findOrFail($id);
        $perangkat->delete();

        $teks = 'Perangkat notifikasi '.$perangkat->user?->name.' ('.($perangkat->perangkat ?? 'tanpa nama').') dihapus';
        BusinessActivityLogger::akses('notifikasi.diubah', $teks, ['perangkat_id' => $id, 'user_id' => $perangkat->user_id]);

        Flux::toast(variant: 'success', text: $teks.'.');
    }

    public function labelPeran(string $nama): string
    {
        return [
            'super-admin' => 'Super Admin', 'direktur' => 'Direksi', 'project-manager' => 'Project Manager',
            'finance' => 'Keuangan', 'staf-keuangan' => 'Staf Keuangan', 'admin-kpr' => 'Admin KPR',
            'admin-sales' => 'Admin Sales', 'admin-teknik' => 'Admin Teknik', 'admin-legal' => 'Admin Legal', 'advisor' => 'Advisor',
        ][$nama] ?? ucwords(str_replace('-', ' ', $nama));
    }

    /** Warna lencana peran — sama dengan halaman User Akses. */
    public function warnaPeran(string $nama): string
    {
        return [
            'super-admin' => 'bg-rose-100 text-rose-700 dark:bg-rose-950/50 dark:text-rose-300',
            'direktur' => 'bg-purple-100 text-purple-700 dark:bg-purple-950/50 dark:text-purple-300',
            'project-manager' => 'bg-violet-100 text-violet-700 dark:bg-violet-950/50 dark:text-violet-300',
            'finance' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300',
            'staf-keuangan' => 'bg-green-100 text-green-700 dark:bg-green-950/50 dark:text-green-300',
            'admin-kpr' => 'bg-blue-100 text-blue-700 dark:bg-blue-950/50 dark:text-blue-300',
            'admin-sales' => 'bg-orange-100 text-orange-700 dark:bg-orange-950/50 dark:text-orange-300',
            'admin-teknik' => 'bg-amber-100 text-amber-700 dark:bg-amber-950/50 dark:text-amber-300',
            'admin-legal' => 'bg-cyan-100 text-cyan-700 dark:bg-cyan-950/50 dark:text-cyan-300',
        ][$nama] ?? 'bg-zinc-100 text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300';
    }

    public function with(): array
    {
        $peran = $this->daftarPeran();
        $jumlahAturan = NotifikasiAturan::query()->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id');
        $perangkat = NotifikasiPerangkat::query()->latest()->get()->groupBy('user_id');

        // Penerima lonceng beserta HP-nya; pemilik HP yang perannya sudah tidak menerima
        // apa pun tetap tampil supaya HP-nya bisa dihapus. Yang sudah aktif di atas.
        $penerima = User::query()
            ->where(fn ($q) => $q
                ->whereIn('id', $perangkat->keys())
                ->orWhere(fn ($q) => $q->where('is_aktif', true)
                    ->whereHas('roles', fn ($q) => $q->whereIn(config('permission.table_names.roles', 'roles').'.id', $jumlahAturan->keys()))))
            ->with('roles')
            ->get()
            ->map(fn (User $u) => ['user' => $u, 'hp' => $perangkat->get($u->id, collect())])
            ->sortBy([
                fn ($a, $b) => $b['hp']->isNotEmpty() <=> $a['hp']->isNotEmpty(),
                fn ($a, $b) => strcasecmp($a['user']->name, $b['user']->name),
            ])
            ->values();

        return [
            'daftarPeran' => $peran,
            'jumlahAturan' => $jumlahAturan,
            'terpilih' => $peran->firstWhere('name', $this->peran),
            'katalog' => Notifikasi::katalog(),
            'penerima' => $penerima,
            'jumlahAktif' => $penerima->filter(fn ($p) => $p['hp']->isNotEmpty())->count(),
            'sedangTenang' => Notifikasi::sedangJamTenang(Perusahaan::query()->first()),
        ];
    }
}; ?>

<section class="w-full">
    <style>
        .nt-tata { display: grid; gap: 1rem; align-items: start; }
        @media (min-width: 1024px) {
            /* Baris kedua menyerap tinggi daftar kejadian, supaya kartu HP menempel di bawah saklar. */
            .nt-tata { grid-template-columns: minmax(0, 2fr) minmax(0, 1fr); grid-template-rows: auto 1fr; }
            .nt-saklar { grid-column: 2; grid-row: 1; }
            .nt-aturan { grid-column: 1; grid-row: 1 / span 2; }
            .nt-hp { grid-column: 2; grid-row: 2; }
        }

        .nt-peran { display: inline-flex; align-items: center; gap: .4rem; min-height: 2.125rem; padding: 0 .75rem; border: 1px solid #e4e4e7;
                    border-radius: 999px; background: #fff; color: #3f3f46; font-size: .8125rem; font-weight: 600; transition: border-color .15s, background-color .15s; }
        .nt-peran:hover { border-color: #fdba74; }
        .nt-peran:focus-visible { outline: 2px solid #fb923c; outline-offset: 2px; }
        .nt-peran b { font-family: ui-monospace, monospace; font-size: .6875rem; font-weight: 700; color: #a1a1aa; }
        .nt-peran.nt-aktif { border-color: #ea580c; background: #ea580c; color: #fff; }
        .nt-peran.nt-aktif b { color: #ffedd5; }
        .dark .nt-peran { border-color: #3f3f46; background: #18181b; color: #d4d4d8; }
        .dark .nt-peran.nt-aktif { border-color: #ea580c; background: #c2410c; color: #fff; }

        .nt-cek { display: flex; align-items: center; gap: .6rem; padding: .35rem .25rem; border-radius: .375rem; font-size: .875rem; cursor: pointer; }
        .nt-cek:hover { background: #fafafa; }
        .dark .nt-cek:hover { background: #27272a; }
        .nt-cek input { width: 1rem; height: 1rem; flex-shrink: 0; accent-color: #ea580c; cursor: pointer; }

        /* Penerima notifikasi */
        .nt-meter { height: 6px; border-radius: 999px; background: #f4f4f5; overflow: hidden; }
        .nt-meter > i { display: block; height: 100%; border-radius: inherit; background: #ea580c; }
        .dark .nt-meter { background: #27272a; }
        .nt-avatar { display: inline-flex; align-items: center; justify-content: center; width: 2.125rem; height: 2.125rem; flex-shrink: 0;
                     border-radius: 999px; background: #f4f4f5; color: #71717a; font-size: .6875rem; font-weight: 700; letter-spacing: .03em; }
        .nt-avatar.nt-nyala { background: #ffedd5; color: #c2410c; }
        .dark .nt-avatar { background: #27272a; color: #a1a1aa; }
        .dark .nt-avatar.nt-nyala { background: rgb(154 52 18 / .35); color: #fdba74; }
        .nt-perangkat { display: flex; align-items: center; gap: .5rem; padding: .4rem .25rem .4rem .6rem; border-radius: .5rem; background: #fafafa; }
        .dark .nt-perangkat { background: rgb(39 39 42 / .6); }
        .nt-titik { display: inline-block; width: .4rem; height: .4rem; flex-shrink: 0; border-radius: 999px; }
        .nt-ikon { display: inline-flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; flex-shrink: 0;
                   border-radius: .5rem; color: #71717a; transition: background-color .15s, color .15s; }
        .nt-ikon:hover { background: #f4f4f5; color: #ea580c; }
        .nt-ikon-hapus:hover { color: #e11d48; }
        .nt-ikon:disabled { opacity: .4; }
        .nt-ikon:focus-visible { outline: 2px solid #fb923c; outline-offset: 1px; }
        .dark .nt-ikon:hover { background: #3f3f46; }
        .nt-kosong { display: flex; flex-direction: column; align-items: center; padding: 1.5rem 1rem; border: 1px dashed #e4e4e7; border-radius: .5rem; text-align: center; }
        .dark .nt-kosong { border-color: #3f3f46; }
        .nt-cara { border-top: 1px solid #f4f4f5; padding-top: .6rem; font-size: .75rem; color: #52525b; }
        .dark .nt-cara { border-color: #27272a; color: #a1a1aa; }
        .nt-cara summary { cursor: pointer; font-weight: 600; color: #3f3f46; }
        .dark .nt-cara summary { color: #d4d4d8; }
        .nt-cara ol { margin-top: .5rem; display: grid; gap: .4rem; counter-reset: langkah; }
        .nt-cara li { display: flex; gap: .5rem; line-height: 1.45; counter-increment: langkah; }
        .nt-cara li::before { content: counter(langkah); display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
                              width: 1.125rem; height: 1.125rem; margin-top: .05rem; border-radius: 999px; background: #ffedd5; color: #c2410c; font-size: .625rem; font-weight: 700; }
    </style>

    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">
        <div class="mb-6 flex items-center gap-3">
            <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-linear-to-br from-orange-500 to-orange-700 text-white shadow-sm">
                <flux:icon.bell-alert class="size-6" />
            </div>
            <div>
                <flux:heading size="xl">{{ __('Pengaturan Notifikasi') }}</flux:heading>
                <flux:subheading>{{ __('Kejadian yang masuk ke lonceng dan berbunyi di HP, per peran.') }}</flux:subheading>
            </div>
        </div>

        <div class="nt-tata">
            {{-- ===== SAKLAR & JAM TENANG ===== --}}
            <div class="nt-saklar rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:heading size="lg">{{ __('Notifikasi ke HP') }}</flux:heading>

                <div class="mt-3 flex items-start justify-between gap-4">
                    <div>
                        <div class="text-sm font-medium text-zinc-800 dark:text-zinc-200">{{ __('Kirim notifikasi ke HP') }}</div>
                        <div class="mt-0.5 text-xs text-zinc-500">{{ __('Dimatikan: tidak ada HP yang berbunyi. Lonceng tetap berjalan.') }}</div>
                    </div>
                    <flux:switch wire:model.live="hpAktif" :aria-label="__('Kirim notifikasi ke HP')" />
                </div>

                <div class="mt-4 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <div class="text-sm font-medium text-zinc-800 dark:text-zinc-200">{{ __('Jam tenang') }}</div>
                            <div class="mt-0.5 text-xs text-zinc-500">{{ __('Di rentang jam ini HP tidak dikirimi notifikasi; kejadiannya tetap masuk lonceng.') }}</div>
                        </div>
                        <flux:switch wire:model.live="jamTenang" :aria-label="__('Jam tenang')" />
                    </div>

                    @if ($jamTenang)
                        <form wire:submit="simpanJamTenang" class="mt-3 flex flex-wrap items-end gap-2">
                            <div class="w-28">
                                <flux:input type="time" wire:model="jamMulai" :label="__('Mulai')" />
                            </div>
                            <div class="w-28">
                                <flux:input type="time" wire:model="jamSelesai" :label="__('Selesai')" />
                            </div>
                            <flux:button type="submit" variant="primary">{{ __('Simpan') }}</flux:button>
                        </form>
                        <flux:error name="jamMulai" />
                        <flux:error name="jamSelesai" />
                        <p class="mt-2 text-xs {{ $sedangTenang ? 'font-semibold text-amber-700 dark:text-amber-400' : 'text-zinc-500' }}">
                            {{ $sedangTenang ? __('Sekarang sedang jam tenang') : __('Sekarang di luar jam tenang') }} ({{ now()->format('H.i') }} WIB).
                        </p>
                    @endif
                </div>
            </div>

            {{-- ===== KEJADIAN PER PERAN ===== --}}
            <div class="nt-aturan rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                    <flux:heading size="lg">{{ __('Kejadian per peran') }}</flux:heading>
                    <span class="text-xs text-zinc-500">{{ __('Centang langsung tersimpan · berlaku untuk lonceng dan HP') }}</span>
                </div>

                <div class="mt-3 flex flex-wrap gap-1.5" role="group" aria-label="{{ __('Pilih peran') }}">
                    @foreach ($daftarPeran as $r)
                        <button type="button" wire:key="peran-{{ $r->id }}" wire:click="$set('peran', '{{ $r->name }}')"
                                @class(['nt-peran', 'nt-aktif' => $r->name === $peran]) aria-pressed="{{ $r->name === $peran ? 'true' : 'false' }}">
                            {{ $this->labelPeran($r->name) }}
                            <b>{{ $jumlahAturan[$r->id] ?? 0 }}</b>
                        </button>
                    @endforeach
                </div>

                @if ($terpilih)
                    <p class="mt-3 text-sm text-zinc-600 dark:text-zinc-400">
                        <b class="text-zinc-900 dark:text-white">{{ $this->labelPeran($terpilih->name) }}</b>
                        · {{ $terpilih->users_count }} {{ __('orang') }}
                        · {{ count($pilihan) }} {{ __('kejadian dipilih') }}
                        @if ($pilihan === [])
                            — <span class="text-amber-700 dark:text-amber-400">{{ __('peran ini tidak punya lonceng') }}</span>
                        @endif
                    </p>

                    <div class="mt-3 grid gap-3 md:grid-cols-2" wire:key="aturan-{{ $terpilih->id }}">
                        @foreach ($katalog as $kelompok => $isi)
                            @php
                                $nyala = count(array_intersect(array_keys($isi), $pilihan));
                                $semua = $nyala === count($isi);
                            @endphp
                            <div class="rounded-md border border-zinc-100 p-3 dark:border-zinc-800" wire:key="kelompok-{{ $kelompok }}">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-[11px] font-bold uppercase tracking-wider text-zinc-500">
                                        {{ Notifikasi::KELOMPOK[$kelompok] }}
                                        <span class="ml-1 font-mono tabular-nums">{{ $nyala }}/{{ count($isi) }}</span>
                                    </span>
                                    <button type="button" wire:click="aturKelompok('{{ $kelompok }}', {{ $semua ? 'false' : 'true' }})"
                                            class="text-xs font-semibold text-orange-700 hover:underline dark:text-orange-400">
                                        {{ $semua ? __('Kosongkan') : __('Pilih semua') }}
                                    </button>
                                </div>
                                <div class="mt-1.5">
                                    @foreach ($isi as $kode => $nama)
                                        <label class="nt-cek" wire:key="cek-{{ $kode }}">
                                            <input type="checkbox" value="{{ $kode }}" wire:model.live="pilihan">
                                            <span class="text-zinc-800 dark:text-zinc-200">{{ $nama }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            {{-- ===== PENERIMA & HP-NYA ===== --}}
            @php
                $totalPenerima = $penerima->count();
                $persenAktif = $totalPenerima ? round($jumlahAktif / $totalPenerima * 100) : 0;
            @endphp
            <div class="nt-hp rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:heading size="lg">{{ __('Penerima notifikasi') }}</flux:heading>
                <p class="mt-0.5 text-xs text-zinc-500">{{ __('HP hanya berbunyi untuk yang sudah mengaktifkannya.') }}</p>

                @if ($totalPenerima === 0)
                    <div class="nt-kosong mt-3">
                        <flux:icon.bell-slash class="size-6 text-zinc-400" />
                        <p class="mt-2 text-sm font-medium text-zinc-700 dark:text-zinc-300">{{ __('Belum ada penerima') }}</p>
                        <p class="mt-0.5 text-xs text-zinc-500">{{ __('Centang kejadian untuk sebuah peran di Kejadian per peran.') }}</p>
                    </div>
                @else
                    <div class="mt-3">
                        <div class="flex items-baseline justify-between gap-2 text-xs text-zinc-500">
                            <span>
                                <b class="text-base font-semibold tabular-nums text-zinc-900 dark:text-white">{{ $jumlahAktif }}</b>
                                {{ __('dari') }} {{ $totalPenerima }} {{ __('orang aktif di HP') }}
                            </span>
                            <span class="tabular-nums">{{ $persenAktif }}%</span>
                        </div>
                        <div class="nt-meter mt-1.5"><i style="width: {{ $persenAktif }}%"></i></div>
                    </div>

                    <ul class="mt-2 divide-y divide-zinc-100 dark:divide-zinc-800">
                        @foreach ($penerima as ['user' => $u, 'hp' => $hp])
                            <li class="flex gap-3 py-3" wire:key="penerima-{{ $u->id }}">
                                <span @class(['nt-avatar', 'nt-nyala' => $hp->isNotEmpty()])>{{ $u->initials() }}</span>
                                <div class="min-w-0 flex-1">
                                    <div class="flex items-center justify-between gap-2">
                                        <span class="min-w-0 truncate text-sm font-semibold text-zinc-900 dark:text-white">{{ $u->name }}</span>
                                        @if ($hp->isNotEmpty())
                                            <span class="shrink-0 text-[11px] font-semibold text-emerald-700 dark:text-emerald-400">{{ $hp->count() }} {{ __('HP aktif') }}</span>
                                        @else
                                            <span class="shrink-0 text-[11px] text-zinc-400">{{ __('Belum aktif') }}</span>
                                        @endif
                                    </div>
                                    <div class="mt-1 flex flex-wrap gap-1">
                                        @foreach ($u->roles as $r)
                                            <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold {{ $this->warnaPeran($r->name) }}">{{ $this->labelPeran($r->name) }}</span>
                                        @endforeach
                                    </div>

                                    @foreach ($hp as $p)
                                        @php
                                            $gagal = $p->terakhir_gagal_at && (! $p->terakhir_terkirim_at || $p->terakhir_gagal_at->gt($p->terakhir_terkirim_at));
                                            $warna = $gagal ? '#e11d48' : ($p->terakhir_terkirim_at ? '#10b981' : '#a1a1aa');
                                        @endphp
                                        <div class="nt-perangkat mt-2" wire:key="hp-{{ $p->id }}">
                                            <flux:icon.device-phone-mobile class="size-4 shrink-0 text-zinc-400" />
                                            <div class="min-w-0 flex-1">
                                                <div class="truncate text-xs font-medium text-zinc-800 dark:text-zinc-200">{{ $p->perangkat ?? __('Perangkat') }}</div>
                                                <div class="flex items-center gap-1.5 text-[11px] text-zinc-500">
                                                    <span class="nt-titik" style="background: {{ $warna }}"></span>
                                                    <span class="truncate">
                                                        @if ($gagal)
                                                            {{ __('Gagal') }} {{ $p->terakhir_gagal_at->diffForHumans() }}
                                                        @elseif ($p->terakhir_terkirim_at)
                                                            {{ __('Terkirim') }} {{ $p->terakhir_terkirim_at->diffForHumans() }}
                                                        @else
                                                            {{ __('Aktif sejak') }} {{ $p->created_at->translatedFormat('d M Y') }}
                                                        @endif
                                                    </span>
                                                </div>
                                            </div>
                                            <button type="button" class="nt-ikon" wire:click="cobaPerangkat({{ $p->id }})"
                                                    wire:loading.attr="disabled" wire:target="cobaPerangkat({{ $p->id }})"
                                                    title="{{ __('Kirim percobaan') }}" aria-label="{{ __('Kirim percobaan ke :hp milik :nama', ['hp' => $p->perangkat ?? 'perangkat', 'nama' => $u->name]) }}">
                                                <flux:icon.paper-airplane class="size-4" />
                                            </button>
                                            <button type="button" class="nt-ikon nt-ikon-hapus" wire:click="hapusPerangkat({{ $p->id }})"
                                                    wire:confirm="{{ __('Hapus perangkat ini? HP tersebut berhenti menerima notifikasi sampai diaktifkan lagi dari lonceng.') }}"
                                                    title="{{ __('Hapus') }}" aria-label="{{ __('Hapus :hp milik :nama', ['hp' => $p->perangkat ?? 'perangkat', 'nama' => $u->name]) }}">
                                                <flux:icon.trash class="size-4" />
                                            </button>
                                        </div>
                                        @if ($gagal)
                                            <p class="mt-1 text-[11px] leading-snug text-rose-700 dark:text-rose-400">{{ $p->galat }}</p>
                                        @endif
                                    @endforeach
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif

                <details class="nt-cara mt-2">
                    <summary>{{ __('Cara mengaktifkan di HP') }}</summary>
                    <ol>
                        <li>{{ __('Buka ERP di HP. Untuk iPhone, pasang dulu ke Layar Utama (Bagikan › Tambahkan ke Layar Utama), lalu buka dari ikonnya.') }}</li>
                        <li>{{ __('Ketuk lonceng di pojok kanan atas.') }}</li>
                        <li>{{ __('Tekan Aktifkan notifikasi, lalu pilih Izinkan. Notifikasi percobaan langsung masuk.') }}</li>
                    </ol>
                </details>
            </div>
        </div>
    </div>
</section>
