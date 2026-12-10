<?php

use App\Livewire\Concerns\MemilihRekanan;
use App\Livewire\Concerns\MengelolaLampiranJurnal;
use App\Models\Akunting\Jurnal;
use App\Models\Master\Coa;
use App\Models\Master\Perusahaan;
use App\Services\JurnalService;
use App\Support\RekananPilihan;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new #[Title('Jurnal Umum')] class extends Component
{
    use MemilihRekanan;
    use MengelolaLampiranJurnal;
    use WithFileUploads;
    use WithPagination;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'from')]
    public string $filterFrom = '';

    #[Url(as: 'to')]
    public string $filterTo = '';

    #[Url(as: 'status')]
    public string $filterStatus = '';

    #[Url(as: 'per')]
    public string $perPage = '20';

    // Form state
    public ?int $editId = null;

    public string $tanggal = '';

    public string $no_bukti = '';

    public string $kategori_bukti = 'KAS';

    /** Kategori dipilih sendiri, bukan mengikuti akun di baris jurnal. */
    public bool $kategoriManual = false;

    /** No bukti jurnal yang sedang diedit, sebelum kategori/bulannya diganti. */
    public string $noBuktiAsli = '';

    public string $keterangan = '';

    /**
     * Rekanan disimpan sebagai satu string "App\Models\...\Sales:7" supaya cukup satu
     * input per baris; dipecah jadi type/id waktu simpan.
     *
     * @var array<int, array{coa_id:?int, debet:string, kredit:string, rekanan:string}>
     */
    public array $detail = [];

    // View detail modal state
    public ?int $viewId = null;

    /** @var list<string> id jurnal draft yang dicentang untuk diposting sekaligus */
    public array $dipilih = [];

    /** 'terpilih' (yang dicentang) atau 'saringan' (semua draft sesuai saringan). */
    public string $postingMassal = '';

    public int $konfirmJumlah = 0;

    public float $konfirmNilai = 0;

    // Confirm modal state (untuk post/reverse/hapus)
    public ?string $confirmAction = null;

    public ?int $confirmJurnalId = null;

    public string $confirmJurnalLabel = '';

    public function mount(): void
    {
        $this->tanggal = now()->toDateString();
        $this->resetDetail();
    }

    protected function resetDetail(): void
    {
        $this->detail = [
            $this->barisKosong(),
            $this->barisKosong(),
        ];
    }

    /** Auto-generate no bukti berdasarkan kategori + tanggal. */
    protected function generateNoBukti(?string $tanggal = null, ?string $kategori = null): string
    {
        $perusahaanId = Perusahaan::query()->value('id');
        $kat = $kategori ?? $this->kategori_bukti ?? 'KAS';
        $tgl = $tanggal ?? $this->tanggal ?? now()->toDateString();

        return app(JurnalService::class)->generateNoBukti($perusahaanId, $kat, $tgl);
    }

    public function updatedKategoriBukti(): void
    {
        $this->kategoriManual = true;
        $this->pratinjauNoBukti();
    }

    public function updatedTanggal(): void
    {
        $this->pratinjauNoBukti();
    }

    /** Selama kategori belum dipilih sendiri, kategori mengikuti akun kas/bank/akumulasi di baris jurnal. */
    public function updatedDetail(mixed $nilai, ?string $kunci = null): void
    {
        $gantiAkun = $kunci === null || ! str_contains($kunci, '.') || str_ends_with($kunci, 'coa_id');
        if ($this->kategoriManual || ! $gantiAkun) {
            return;
        }

        $saran = Jurnal::kategoriDariAkun(Coa::whereIn('id', collect($this->detail)->pluck('coa_id')->filter())->pluck('kode'));
        if ($saran && $saran !== $this->kategori_bukti) {
            $this->kategori_bukti = $saran;
            $this->pratinjauNoBukti();
        }
    }

    /**
     * Nomor yang dipakai saat disimpan. Saat edit, nomor lama tetap selama kategori dan
     * bulannya sama — aturan yang sama dengan JurnalService::update().
     */
    protected function pratinjauNoBukti(): void
    {
        $prefix = app(JurnalService::class)->prefixNoBukti($this->kategori_bukti, $this->tanggal ?: now()->toDateString());

        $this->no_bukti = $this->editId && str_starts_with($this->noBuktiAsli, $prefix)
            ? $this->noBuktiAsli
            : $this->generateNoBukti();
    }

    public function updated($property): void
    {
        if (str_starts_with($property, 'filter') || $property === 'search' || $property === 'perPage') {
            $this->resetPage();
            $this->dipilih = [];
        }
    }

    /** @return array{coa_id:?int, debet:string, kredit:string, rekanan:string} */
    protected function barisKosong(): array
    {
        return ['coa_id' => null, 'debet' => '', 'kredit' => '', 'rekanan' => ''];
    }

    public function tambahBaris(): void
    {
        $this->detail[] = $this->barisKosong();
    }

    /** Buka pemilih rekanan untuk satu baris detail. */
    public function openRekanan(int $index): void
    {
        if (! isset($this->detail[$index])) {
            return;
        }
        $this->bukaRekanan((string) $index);
    }

    protected function terapkanRekanan(string $nilai, ?string $tujuan): void
    {
        if ($tujuan !== null && isset($this->detail[(int) $tujuan])) {
            $this->detail[(int) $tujuan]['rekanan'] = $nilai;
        }
    }

    public function kosongkanRekanan(int $index): void
    {
        if (isset($this->detail[$index])) {
            $this->detail[$index]['rekanan'] = '';
        }
    }

    public function hapusBaris(int $index): void
    {
        if (count($this->detail) <= 2) {
            Flux::toast('Minimal 2 baris detail.', variant: 'warning');
            return;
        }
        unset($this->detail[$index]);
        $this->detail = array_values($this->detail);
    }

    public function getTotalDebetProperty(): float
    {
        return collect($this->detail)->sum(fn ($r) => (float) str_replace([',', '.'], ['.', ''], $r['debet'] ?: '0'));
    }

    public function getTotalKreditProperty(): float
    {
        return collect($this->detail)->sum(fn ($r) => (float) str_replace([',', '.'], ['.', ''], $r['kredit'] ?: '0'));
    }

    public function getSelisihProperty(): float
    {
        return $this->totalDebet - $this->totalKredit;
    }

    public function getIsBalancedProperty(): bool
    {
        return abs($this->selisih) < 0.01 && $this->totalDebet > 0;
    }

    public function openCreate(): void
    {
        abort_unless(Auth::user()?->can('jurnal.umum.kelola'), 403);

        $this->reset(['editId', 'keterangan', 'kategoriManual', 'noBuktiAsli']);
        $this->tanggal = now()->toDateString();
        $this->kategori_bukti = 'KAS';
        $this->no_bukti = $this->generateNoBukti($this->tanggal, $this->kategori_bukti);
        $this->resetDetail();
        $this->resetErrorBag();
        Flux::modal('form-jurnal')->show();
    }

    public function openView(int $id): void
    {
        $this->viewId = $id;
        Flux::modal('view-jurnal')->show();
    }

    /** Buka modal konfirmasi untuk post/reverse/hapus. */
    public function openConfirm(string $action, int $id, string $label): void
    {
        $this->confirmAction = $action;
        $this->confirmJurnalId = $id;
        $this->confirmJurnalLabel = $label;
        Flux::modal('confirm-jurnal')->show();
    }

    public function executeConfirm(): void
    {
        if (! $this->confirmAction || ! $this->confirmJurnalId) {
            return;
        }
        $id = $this->confirmJurnalId;
        $action = $this->confirmAction;

        // Reset state dulu biar modal close bersih
        $this->reset(['confirmAction', 'confirmJurnalId', 'confirmJurnalLabel']);
        Flux::modal('confirm-jurnal')->close();

        match ($action) {
            'post' => $this->postJurnal($id),
            'reverse' => $this->reverseJurnal($id),
            'hapus' => $this->hapusJurnal($id),
            default => null,
        };
    }

    public function openEdit(int $id): void
    {
        abort_unless(Auth::user()?->can('jurnal.umum.kelola'), 403);

        $j = Jurnal::with('detail')->findOrFail($id);
        if ($j->isPosted()) {
            Flux::toast('Jurnal sudah posted, tidak bisa diedit.', variant: 'warning');
            return;
        }
        $this->editId = $j->id;
        $this->tanggal = $j->tanggal->toDateString();
        $this->noBuktiAsli = $j->no_bukti;
        $this->kategori_bukti = $j->kategori_bukti ?: 'KAS';
        // PENJ, HPP, RJE selalu pilihan sendiri — jangan sampai tergeser oleh akun kas di barisnya.
        $this->kategoriManual = ! in_array($this->kategori_bukti, ['KAS', 'BANK', 'AKM'], true);
        $this->keterangan = (string) $j->keterangan;
        $this->detail = $j->detail->map(fn ($d) => [
            'coa_id' => $d->coa_id,
            'debet' => $d->debet > 0 ? number_format((float) $d->debet, 0, ',', '.') : '',
            'kredit' => $d->kredit > 0 ? number_format((float) $d->kredit, 0, ',', '.') : '',
            'rekanan' => RekananPilihan::nilai($d->rekanan_type, $d->rekanan_id),
        ])->toArray();
        // Jurnal yang nomornya sudah tidak cocok dengan kategorinya langsung terlihat akan dinomori ulang.
        $this->pratinjauNoBukti();
        $this->resetErrorBag();
        Flux::modal('form-jurnal')->show();
    }

    protected function parseNominal(string $v): float
    {
        return (float) str_replace(['.', ','], ['', '.'], trim($v));
    }

    public function simpan(bool $langsungPost = false): void
    {
        abort_unless(Auth::user()?->can('jurnal.umum.kelola'), 403);

        // "Simpan & Posting" memanggil service langsung, jadi izin posting harus dicek
        // di sini juga — kalau tidak, tombol itu jadi jalan pintas melewati jurnal.post.
        if ($langsungPost) {
            abort_unless(Auth::user()?->can('jurnal.post'), 403);
        }

        // Pesan dari percobaan sebelumnya dibuang, supaya yang tampil hanya masalah yang masih ada.
        $this->resetErrorBag();

        $this->validate([
            'tanggal' => 'required|date',
            'detail' => 'required|array|min:2',
            'detail.*.coa_id' => 'required|exists:coa,id',
        ], attributes: [
            'detail.*.coa_id' => 'Kode Akun',
        ]);

        $perusahaanId = Perusahaan::query()->value('id');
        if (! $perusahaanId) {
            Flux::toast('Master Perusahaan belum ada.', variant: 'danger');
            return;
        }

        // Guard: pas CREATE, no_bukti selalu di-regenerate server-side (user tidak bisa manipulasi).
        // Pas EDIT, no_bukti tetap dari record existing (tidak boleh diubah).
        if (! $this->editId) {
            $this->no_bukti = app(JurnalService::class)->generateNoBukti(
                $perusahaanId,
                $this->kategori_bukti,
                $this->tanggal
            );
        }

        // Prep detail. Rekanan opsional — pecah() memulangkan [null, null] kalau kosong
        // atau kalau nilainya tidak ada di daftar yang diizinkan.
        $details = collect($this->detail)->map(function ($r) {
            [$rekananType, $rekananId] = RekananPilihan::pecah($r['rekanan'] ?? '');

            return [
                'coa_id' => (int) $r['coa_id'],
                'debet' => $this->parseNominal($r['debet']),
                'kredit' => $this->parseNominal($r['kredit']),
                'rekanan_type' => $rekananType,
                'rekanan_id' => $rekananId,
            ];
        })->toArray();

        $svc = app(JurnalService::class);

        try {
            if ($this->editId) {
                $jurnal = $svc->update(Jurnal::findOrFail($this->editId), [
                    'tanggal' => $this->tanggal,
                    'kategori_bukti' => $this->kategori_bukti,
                    'keterangan' => $this->keterangan ?: null,
                ], $details);
            } else {
                $jurnal = $svc->create([
                    'perusahaan_id' => $perusahaanId,
                    'tanggal' => $this->tanggal,
                    'no_bukti' => $this->no_bukti,
                    'tipe' => 'umum',
                    'kategori_bukti' => $this->kategori_bukti,
                    'keterangan' => $this->keterangan ?: null,
                ], $details);
            }

            if ($langsungPost) {
                $svc->post($jurnal);
                Flux::toast('Jurnal berhasil disimpan & diposting.', variant: 'success');
            } else {
                Flux::toast('Jurnal berhasil disimpan sebagai draft.', variant: 'success');
            }

            Flux::modal('form-jurnal')->close();
            $this->reset(['editId', 'no_bukti', 'keterangan']);
            $this->resetDetail();
        } catch (\Illuminate\Validation\ValidationException $e) {
            foreach ($e->errors() as $key => $msg) {
                $this->addError($key, is_array($msg) ? $msg[0] : $msg);
            }
        } catch (\Throwable $e) {
            Flux::toast('Gagal simpan: '.$e->getMessage(), variant: 'danger');
        }
    }

    public function simpanDanPost(): void
    {
        $this->simpan(langsungPost: true);
    }

    public function postJurnal(int $id): void
    {
        // Posting memindahkan jurnal ke Buku Besar dan menguncinya — izinnya terpisah
        // dari izin menginput, supaya yang mencatat tidak sekaligus yang mengesahkan.
        abort_unless(Auth::user()?->can('jurnal.post'), 403);

        try {
            $j = Jurnal::findOrFail($id);
            app(JurnalService::class)->post($j);
            Flux::toast('Jurnal berhasil di-posting.', variant: 'success');
        } catch (\Illuminate\Validation\ValidationException $e) {
            Flux::toast(collect($e->errors())->flatten()->first(), variant: 'danger');
        }
    }

    public function reverseJurnal(int $id, string $alasan = 'Pembalikan manual'): void
    {
        // Reversal membuat jurnal baru yang ikut masuk Buku Besar — setara posting.
        abort_unless(Auth::user()?->can('jurnal.post'), 403);

        try {
            $j = Jurnal::findOrFail($id);
            app(JurnalService::class)->reverse($j, $alasan);
            Flux::toast('Jurnal berhasil di-reverse.', variant: 'success');
        } catch (\Illuminate\Validation\ValidationException $e) {
            Flux::toast(collect($e->errors())->flatten()->first(), variant: 'danger');
        }
    }

    public function hapusJurnal(int $id): void
    {
        abort_unless(Auth::user()?->can('jurnal.delete'), 403);

        try {
            $j = Jurnal::findOrFail($id);
            app(JurnalService::class)->delete($j);
            Flux::toast('Jurnal draft berhasil dihapus.', variant: 'success');
        } catch (\Illuminate\Validation\ValidationException $e) {
            Flux::toast(collect($e->errors())->flatten()->first(), variant: 'danger');
        }
    }

    /** Jurnal umum sesuai pencarian dan tanggal; status ikut disaring bila diminta. */
    protected function querySaringan(bool $denganStatus = true): \Illuminate\Database\Eloquent\Builder
    {
        return Jurnal::query()
            ->where('tipe', 'umum')
            ->when($this->search !== '', fn ($q) => $q->where(fn ($qq) => $qq
                ->where('no_bukti', 'like', "%{$this->search}%")
                ->orWhere('keterangan', 'like', "%{$this->search}%")))
            ->when($this->filterFrom !== '', fn ($q) => $q->whereDate('tanggal', '>=', $this->filterFrom))
            ->when($this->filterTo !== '', fn ($q) => $q->whereDate('tanggal', '<=', $this->filterTo))
            ->when($denganStatus && $this->filterStatus !== '', fn ($q) => $q->where('status', $this->filterStatus));
    }

    /** Draft yang akan diposting: yang dicentang, atau semua draft sesuai saringan. */
    protected function idPostingMassal(): array
    {
        $q = $this->querySaringan(denganStatus: false)->where('status', 'draft');

        if ($this->postingMassal === 'terpilih') {
            $q->whereIn('id', array_map('intval', $this->dipilih));
        }

        return $q->pluck('id')->all();
    }

    public function togglePilihHalaman(array $ids): void
    {
        $ids = array_map('strval', $ids);
        $this->dipilih = array_diff($ids, $this->dipilih) === []
            ? array_values(array_diff($this->dipilih, $ids))
            : array_values(array_unique([...$this->dipilih, ...$ids]));
    }

    public function siapkanPostingMassal(string $mode): void
    {
        abort_unless(Auth::user()?->can('jurnal.post'), 403);

        $this->postingMassal = $mode === 'terpilih' ? 'terpilih' : 'saringan';
        $ids = $this->idPostingMassal();

        if ($ids === []) {
            Flux::toast('Tidak ada jurnal draft untuk diposting.', variant: 'warning');

            return;
        }

        $this->konfirmJumlah = count($ids);
        $this->konfirmNilai = (float) \App\Models\Akunting\JurnalDetail::whereIn('jurnal_id', $ids)->sum('debet');
        Flux::modal('posting-massal')->show();
    }

    public function jalankanPostingMassal(): void
    {
        abort_unless(Auth::user()?->can('jurnal.post'), 403);

        $hasil = app(JurnalService::class)->postBanyak($this->idPostingMassal());

        Flux::modal('posting-massal')->close();
        $this->reset(['dipilih', 'postingMassal', 'konfirmJumlah', 'konfirmNilai']);

        $jumlah = count($hasil['diposting']);
        $dilewati = $hasil['dilewati'];
        Flux::toast(
            $dilewati === []
                ? "{$jumlah} jurnal berhasil diposting."
                : "{$jumlah} jurnal diposting. ".count($dilewati).' dilewati karena belum balance atau kurang baris: '.implode(', ', array_slice(array_keys($dilewati), 0, 5)).(count($dilewati) > 5 ? ', …' : '').'.',
            variant: $dilewati === [] ? 'success' : 'warning',
        );
    }

    public function with(): array
    {
        $q = $this->querySaringan()
            ->with(['detail', 'createdBy:id,name'])
            ->withCount('lampiran');

        // Summary stats — semua jurnal umum (tidak kena filter list)
        $totalUmum = Jurnal::where('tipe', 'umum')->count();
        $totalPosted = Jurnal::where('tipe', 'umum')->where('status', 'posted')->count();
        $totalDraft = Jurnal::where('tipe', 'umum')->where('status', 'draft')->count();
        $nilaiBulanIni = (float) \DB::table('jurnal_detail as jd')
            ->join('jurnal as j', 'j.id', 'jd.jurnal_id')
            ->where('j.tipe', 'umum')
            ->where('j.status', 'posted')
            ->whereBetween('j.tanggal', [now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString()])
            ->sum('jd.debet');

        // View detail jurnal
        $viewJurnal = null;
        if ($this->viewId) {
            $viewJurnal = Jurnal::with(['detail.coa:id,kode,nama', 'detail.rekanan', 'createdBy:id,name', 'postedBy:id,name'])
                ->find($this->viewId);
        }

        $user = Auth::user();

        return $this->dataRekanan() + $this->dataLampiran() + [
            // Tombol disembunyikan sesuai izin; penjagaan sebenarnya tetap di method,
            // karena menyembunyikan tombol bukan pengamanan.
            'bolehKelola' => (bool) $user?->can('jurnal.umum.kelola'),
            'bolehPost' => (bool) $user?->can('jurnal.post'),
            'bolehHapus' => (bool) $user?->can('jurnal.delete'),
            'jumlahDraftSaringan' => $user?->can('jurnal.post') ? $this->querySaringan(denganStatus: false)->where('status', 'draft')->count() : 0,
            'jurnalList' => $q->orderByDesc('tanggal')->orderByDesc('id')
                ->paginate((int) $this->perPage),
            'coaOptions' => Coa::query()
                ->where('is_aktif', true)
                ->where('is_header', false)
                ->orderBy('kode')
                ->get(['id', 'kode', 'nama']),
            'stats' => [
                'total' => $totalUmum,
                'posted' => $totalPosted,
                'draft' => $totalDraft,
                'nilai_bulan_ini' => $nilaiBulanIni,
            ],
            'viewJurnal' => $viewJurnal,
        ];
    }
}; ?>

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">

        {{-- HEADER --}}
        <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div class="flex items-center gap-3">
                <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-linear-to-br from-amber-500 to-amber-700 text-white shadow-sm">
                    <flux:icon.calculator class="size-6" />
                </div>
                <div>
                    <div class="flex items-center gap-2">
                        <flux:heading size="xl">{{ __('Jurnal Umum') }}</flux:heading>
                        <x-info-button title="Jurnal Umum">
                            <p>Form input jurnal manual. Pilih tanggal, kategori (BANK/KAS/AKM/dll), lalu isi minimal 2 baris detail: 1 debet + 1 kredit dgn nominal sama.</p>
                            <p class="mt-2">Aturan Debet/Kredit per tipe akun:</p>
                            <ul class="ml-4 mt-1 list-disc space-y-0.5">
                                <li>Aset &amp; Beban — bertambah di <strong>Debet</strong></li>
                                <li>Kewajiban, Modal, Pendapatan — bertambah di <strong>Kredit</strong></li>
                            </ul>
                            <p class="mt-2">Contoh: bayar material Rp 5jt via bank →
                            Debet: <em>Persediaan Material</em> 5jt · Kredit: <em>Bank BTN</em> 5jt.</p>
                            <p class="mt-2 text-xs text-zinc-500">No bukti auto-generate per kategori (BANK/07/26/0001, KAS/07/26/0001). Setelah disimpan, jurnal masuk daftar di bawah — bisa di-edit/hapus/post dari sana.</p>
                        </x-info-button>
                    </div>
                    <flux:subheading>{{ __('Catatan pertama seluruh transaksi keuangan (double-entry: debet = kredit).') }}</flux:subheading>
                </div>
            </div>
            <div class="flex gap-2">
                <x-tombol-panduan modul="akunting" class="self-center" />
                @if ($bolehKelola)
                    <flux:button variant="primary" icon="plus" wire:click="openCreate">
                        {{ __('Buat Jurnal Baru') }}
                    </flux:button>
                @endif
            </div>
        </div>

        {{-- SUMMARY CARDS --}}
        <div class="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
                <div class="text-xs font-medium uppercase tracking-wide text-zinc-500 dark:text-zinc-400">Total Jurnal Umum</div>
                <div class="mt-1 font-mono text-2xl font-bold tabular-nums">{{ number_format($stats['total']) }}</div>
            </div>
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 dark:border-emerald-900/40 dark:bg-emerald-950/30">
                <div class="text-xs font-medium uppercase tracking-wide text-emerald-700 dark:text-emerald-400">Posted</div>
                <div class="mt-1 font-mono text-2xl font-bold tabular-nums text-emerald-900 dark:text-emerald-200">{{ number_format($stats['posted']) }}</div>
            </div>
            <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 dark:border-amber-900/40 dark:bg-amber-950/30">
                <div class="text-xs font-medium uppercase tracking-wide text-amber-700 dark:text-amber-400">Draft</div>
                <div class="mt-1 font-mono text-2xl font-bold tabular-nums text-amber-900 dark:text-amber-200">{{ number_format($stats['draft']) }}</div>
            </div>
            <div class="rounded-lg border border-blue-200 bg-blue-50 p-4 dark:border-blue-900/40 dark:bg-blue-950/30">
                <div class="text-xs font-medium uppercase tracking-wide text-blue-700 dark:text-blue-400">Nilai Bulan Ini</div>
                <div class="mt-1 font-mono text-lg font-bold tabular-nums text-blue-900 dark:text-blue-200">Rp {{ number_format($stats['nilai_bulan_ini'], 0, ',', '.') }}</div>
            </div>
        </div>

        {{-- FILTER --}}
        <div class="mb-4 flex flex-wrap items-end gap-3 rounded-lg border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <div class="min-w-56 flex-1">
                <flux:input wire:model.live.debounce.300ms="search" placeholder="Cari no bukti / keterangan..." icon="magnifying-glass" />
            </div>
            <div>
                <flux:input type="date" wire:model.live="filterFrom" label="Dari Tgl" />
            </div>
            <div>
                <flux:input type="date" wire:model.live="filterTo" label="Sampai Tgl" />
            </div>
            <div>
                <flux:select wire:model.live="filterStatus" placeholder="Semua Status">
                    <flux:select.option value="">Semua Status</flux:select.option>
                    <flux:select.option value="draft">Draft</flux:select.option>
                    <flux:select.option value="posted">Posted</flux:select.option>
                </flux:select>
            </div>
            <div>
                <flux:select wire:model.live="perPage">
                    <flux:select.option value="20">20 / halaman</flux:select.option>
                    <flux:select.option value="50">50 / halaman</flux:select.option>
                    <flux:select.option value="100">100 / halaman</flux:select.option>
                </flux:select>
            </div>
        </div>

        {{-- POSTING SEKALIGUS --}}
        @if ($bolehPost && $jumlahDraftSaringan > 0)
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm dark:border-amber-900/40 dark:bg-amber-950/30">
                <div class="text-amber-900 dark:text-amber-200">
                    @if (count($dipilih))
                        <span class="font-semibold">{{ count($dipilih) }}</span> jurnal draft dipilih
                    @else
                        Centang jurnal draft untuk memposting beberapa sekaligus, atau posting semua draft sesuai saringan.
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    @if (count($dipilih))
                        <flux:button size="sm" variant="ghost" wire:click="$set('dipilih', [])">Batal pilih</flux:button>
                        <flux:button size="sm" variant="primary" icon="check-circle" wire:click="siapkanPostingMassal('terpilih')">Posting {{ count($dipilih) }} terpilih</flux:button>
                    @endif
                    <flux:button size="sm" icon="check-circle" wire:click="siapkanPostingMassal('saringan')">Posting semua draft ({{ number_format($jumlahDraftSaringan) }})</flux:button>
                </div>
            </div>
        @endif

        {{-- LIST --}}
        <div class="overflow-x-auto rounded-lg border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
            <table class="w-full text-sm">
                <thead class="border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-800">
                    <tr class="text-left text-xs uppercase text-zinc-500 dark:text-zinc-400">
                        @if ($bolehPost)
                            @php $idDraftHalaman = $jurnalList->getCollection()->where('status', 'draft')->pluck('id')->map(fn ($id) => (string) $id)->values()->all(); @endphp
                            <th class="w-10 px-4 py-3">
                                @if ($idDraftHalaman)
                                    <input type="checkbox" class="size-4 rounded" style="accent-color:#059669" aria-label="Pilih semua draft di halaman ini"
                                           wire:click="togglePilihHalaman(@js($idDraftHalaman))" @checked(array_diff($idDraftHalaman, $dipilih) === [])>
                                @endif
                            </th>
                        @endif
                        <th class="px-4 py-3 font-semibold">Tanggal</th>
                        <th class="px-4 py-3 font-semibold">No Bukti</th>
                        <th class="px-4 py-3 font-semibold">Keterangan</th>
                        <th class="px-4 py-3 text-right font-semibold">Total Debet</th>
                        <th class="px-4 py-3 text-right font-semibold">Total Kredit</th>
                        <th class="px-4 py-3 text-center font-semibold">Status</th>
                        <th class="px-4 py-3 text-center font-semibold">Berkas</th>
                        <th class="px-4 py-3 font-semibold">Dibuat oleh</th>
                        <th class="px-4 py-3 text-right font-semibold">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                    @forelse ($jurnalList as $j)
                        @php
                            $totalDebet = $j->detail->sum('debet');
                            $totalKredit = $j->detail->sum('kredit');
                        @endphp
                        <tr class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40" wire:key="jurnal-{{ $j->id }}">
                            @if ($bolehPost)
                                <td class="px-4 py-2.5">
                                    @if ($j->isDraft())
                                        <input type="checkbox" value="{{ $j->id }}" wire:model.live="dipilih" class="size-4 rounded" style="accent-color:#059669" aria-label="Pilih {{ $j->no_bukti }}">
                                    @endif
                                </td>
                            @endif
                            <td class="px-4 py-2.5 whitespace-nowrap font-mono text-xs">
                                {{ $j->tanggal->format('d M Y') }}
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap font-mono text-xs font-semibold">
                                {{ $j->no_bukti }}
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="line-clamp-2">{{ $j->keterangan ?: '-' }}</span>
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap text-right font-mono tabular-nums">
                                {{ number_format((float) $totalDebet, 0, ',', '.') }}
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap text-right font-mono tabular-nums">
                                {{ number_format((float) $totalKredit, 0, ',', '.') }}
                            </td>
                            <td class="px-4 py-2.5 text-center">
                                @if ($j->status === 'posted')
                                    <flux:badge color="emerald" size="sm">Posted</flux:badge>
                                @else
                                    <flux:badge color="amber" size="sm">Draft</flux:badge>
                                @endif
                            </td>
                            <td class="px-4 py-2.5 text-center">
                                {{-- Ada berkas pendukung atau belum — kelihatan tanpa perlu buka menu --}}
                                <button type="button" wire:click="bukaLampiran({{ $j->id }})"
                                        title="{{ $j->lampiran_count ? $j->lampiran_count.' berkas pendukung' : 'Belum ada berkas pendukung' }}"
                                        @class([
                                            'inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-xs',
                                            'font-semibold text-emerald-600 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/40' => $j->lampiran_count,
                                            'text-zinc-300 hover:bg-zinc-100 hover:text-zinc-500 dark:text-zinc-600 dark:hover:bg-zinc-800' => ! $j->lampiran_count,
                                        ])>
                                    <flux:icon.paper-clip class="size-4" />
                                    {{ $j->lampiran_count ?: '' }}
                                </button>
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap text-xs text-zinc-600 dark:text-zinc-400">
                                {{ $j->createdBy?->name ?? '-' }}
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap text-right">
                                <flux:dropdown position="bottom" align="end">
                                    <flux:button size="xs" icon="ellipsis-horizontal" variant="ghost" />
                                    <flux:menu>
                                        <flux:menu.item icon="eye" wire:click="openView({{ $j->id }})">Lihat Detail</flux:menu.item>
                                        <flux:menu.item icon="paper-clip" wire:click="bukaLampiran({{ $j->id }})">
                                            Berkas Pendukung
                                            @if ($j->lampiran_count)
                                                ({{ $j->lampiran_count }})
                                            @endif
                                        </flux:menu.item>
                                        @if ($j->isDraft())
                                            @if ($bolehKelola)
                                                <flux:menu.item icon="pencil" wire:click="openEdit({{ $j->id }})">Edit</flux:menu.item>
                                            @endif
                                            @if ($bolehPost)
                                                <flux:menu.item icon="check-circle" wire:click="openConfirm('post', {{ $j->id }}, '{{ $j->no_bukti }}')">
                                                    Posting
                                                </flux:menu.item>
                                            @endif
                                            @if ($bolehHapus)
                                                <flux:menu.separator />
                                                <flux:menu.item icon="trash" variant="danger" wire:click="openConfirm('hapus', {{ $j->id }}, '{{ $j->no_bukti }}')">
                                                    Hapus
                                                </flux:menu.item>
                                            @endif
                                        @else
                                            {{-- Jurnal posted tidak bisa diedit. Ditampilkan mati, bukan
                                                 dihilangkan, supaya jelas kenapa pilihannya tidak ada. --}}
                                            <flux:menu.separator />
                                            <flux:menu.item icon="lock-closed" disabled>
                                                Sudah diposting — perbaikan lewat Reverse
                                            </flux:menu.item>
                                            @if ($bolehPost)
                                                <flux:menu.item icon="arrow-uturn-left" wire:click="openConfirm('reverse', {{ $j->id }}, '{{ $j->no_bukti }}')">
                                                    Reverse
                                                </flux:menu.item>
                                            @endif
                                        @endif
                                    </flux:menu>
                                </flux:dropdown>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $bolehPost ? 10 : 9 }}" class="px-4 py-12 text-center text-zinc-400 dark:text-zinc-500">
                                Belum ada jurnal umum. Klik <strong>Buat Jurnal Baru</strong> untuk mulai.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- PAGINATION --}}
        <div class="mt-4">
            {{ $jurnalList->links() }}
        </div>

    </div>

    {{-- MODAL FORM --}}
    <flux:modal name="form-jurnal" @class(['max-w-5xl'])>
        <div class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editId ? 'Edit Jurnal Umum' : 'Buat Jurnal Umum Baru' }}
                </flux:heading>
                <flux:subheading>
                    Total debet harus sama dengan total kredit sebelum jurnal bisa diposting.
                </flux:subheading>
            </div>

            {{-- Header form --}}
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <flux:select wire:model.live="kategori_bukti" label="Kategori Jurnal" required
                             description="Mengikuti akun kas, bank, atau akumulasi penyusutan yang dipilih. Bisa diganti.">
                    @foreach (\App\Models\Akunting\Jurnal::KATEGORI_BUKTI as $kode => $label)
                        <flux:select.option value="{{ $kode }}">{{ $kode }} — {{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input type="date" wire:model.live="tanggal" label="Tanggal" required />
                <div>
                    <flux:input wire:model="no_bukti" label="No Bukti" readonly />
                    @if ($editId && $noBuktiAsli !== '' && $no_bukti !== $noBuktiAsli)
                        <p class="mt-1 text-xs text-amber-600">{{ __('Menggantikan :nomor karena kategori atau bulannya berubah.', ['nomor' => $noBuktiAsli]) }}</p>
                    @endif
                </div>
                <div class="sm:col-span-3">
                    <flux:textarea wire:model="keterangan" label="Keterangan" rows="2"
                                   placeholder="Deskripsi transaksi (muncul di buku besar)" />
                </div>
            </div>

            {{-- Detail multi-row --}}
            <div>
                <div class="mb-2 flex items-center justify-between">
                    <flux:heading size="sm">Detail Jurnal</flux:heading>
                    <flux:button size="xs" variant="ghost" icon="plus" wire:click="tambahBaris">Tambah Baris</flux:button>
                </div>

                <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 dark:bg-zinc-800">
                            <tr class="text-left text-xs uppercase text-zinc-500 dark:text-zinc-400">
                                <th class="w-8 px-2 py-2"></th>
                                <th class="px-3 py-2 font-semibold">Kode Akun</th>
                                <th class="px-3 py-2 font-semibold">
                                    Rekanan
                                    <span class="ml-1 font-normal normal-case text-zinc-400">(opsional)</span>
                                </th>
                                <th class="w-40 px-3 py-2 text-right font-semibold">Debet</th>
                                <th class="w-40 px-3 py-2 text-right font-semibold">Kredit</th>
                                <th class="w-10 px-2 py-2"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach ($detail as $i => $row)
                                <tr>
                                    <td class="px-2 py-2 text-center text-xs text-zinc-400">{{ $i + 1 }}</td>
                                    <td class="px-3 py-1.5 min-w-56">
                                        <x-coa-picker
                                            :wire-property="'detail.'.$i.'.coa_id'"
                                            placeholder="Pilih akun..."
                                            :options="$coaOptions"
                                            compact
                                        />
                                        @error("detail.$i.coa_id")
                                            <div class="mt-1 text-xs text-rose-600">{{ $message }}</div>
                                        @enderror
                                        {{-- Penolakan per baris dari JurnalService (debet & kredit kosong, terisi dua-duanya, atau minus). --}}
                                        @error("details.$i")
                                            <div class="mt-1 text-xs text-rose-600">{{ $message }}</div>
                                        @enderror
                                    </td>
                                    <td class="px-3 py-1.5 min-w-44">
                                        @php
                                            $nilaiRekanan = $row['rekanan'] ?? '';
                                            $rk = $nilaiRekanan ? ($rekananLabel[$nilaiRekanan] ?? null) : null;
                                        @endphp
                                        <div class="flex items-center gap-1">
                                            <button type="button" wire:click="openRekanan({{ $i }})"
                                                    class="min-w-0 flex-1 truncate rounded border border-zinc-300 bg-white px-2 py-1.5 text-left text-xs hover:bg-zinc-50 focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500 dark:border-zinc-600 dark:bg-zinc-800 dark:hover:bg-zinc-700">
                                                @if ($rk)
                                                    <span class="text-zinc-800 dark:text-zinc-200">{{ $rk['nama'] }}</span>
                                                    <span class="ml-1 text-[10px] uppercase text-zinc-400">{{ $rk['kategori'] }}</span>
                                                @else
                                                    <span class="text-zinc-400">Pilih rekanan...</span>
                                                @endif
                                            </button>
                                            @if ($rk)
                                                <button type="button" wire:click="kosongkanRekanan({{ $i }})"
                                                        title="Kosongkan rekanan"
                                                        class="shrink-0 rounded p-1 text-zinc-400 hover:bg-zinc-100 hover:text-rose-500 dark:hover:bg-zinc-700">
                                                    <svg class="size-3.5" fill="none" viewBox="0 0 20 20" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 6l8 8m0-8l-8 8" /></svg>
                                                </button>
                                            @endif
                                        </div>
                                    </td>
                                    <td class="px-3 py-1.5">
                                        <div x-data="rupiahInput()" x-init="init('detail.{{ $i }}.debet')">
                                            <input type="text" x-model="display" @input="onInput"
                                                   class="w-full rounded border border-zinc-300 bg-white px-2 py-1 text-right font-mono text-sm placeholder-zinc-400 focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500 dark:border-zinc-600 dark:bg-zinc-800"
                                                   placeholder="0" />
                                        </div>
                                    </td>
                                    <td class="px-3 py-1.5">
                                        <div x-data="rupiahInput()" x-init="init('detail.{{ $i }}.kredit')">
                                            <input type="text" x-model="display" @input="onInput"
                                                   class="w-full rounded border border-zinc-300 bg-white px-2 py-1 text-right font-mono text-sm placeholder-zinc-400 focus:border-blue-500 focus:outline-none focus:ring-1 focus:ring-blue-500 dark:border-zinc-600 dark:bg-zinc-800"
                                                   placeholder="0" />
                                        </div>
                                    </td>
                                    <td class="px-2 py-1.5">
                                        <flux:button size="xs" variant="ghost" icon="trash"
                                                     wire:click="hapusBaris({{ $i }})" />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="border-t-2 border-zinc-300 bg-zinc-50 dark:border-zinc-600 dark:bg-zinc-800">
                            <tr class="font-semibold">
                                <td colspan="3" class="px-3 py-2 text-right">TOTAL</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">
                                    {{ number_format($this->totalDebet, 0, ',', '.') }}
                                </td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">
                                    {{ number_format($this->totalKredit, 0, ',', '.') }}
                                </td>
                                <td></td>
                            </tr>
                            <tr>
                                <td colspan="3" class="px-3 py-2 text-right text-xs text-zinc-500">Selisih (Debet - Kredit)</td>
                                <td colspan="2" class="px-3 py-2 text-right font-mono tabular-nums font-semibold
                                                       {{ $this->isBalanced ? 'text-emerald-600' : 'text-rose-600' }}">
                                    @if ($this->isBalanced)
                                        ✓ Balance
                                    @else
                                        {{ number_format($this->selisih, 0, ',', '.') }}
                                    @endif
                                </td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                @if ($errors->has('details.*'))
                    <div class="mt-2 text-sm text-rose-600">Belum tersimpan — ada baris yang perlu dibetulkan, lihat pesan merah di baris tersebut. Baris yang tidak dipakai bisa dihapus dengan ikon tempat sampah.</div>
                @endif
                @error('balance')<div class="mt-2 text-sm text-rose-600">{{ $message }}</div>@enderror
                @error('no_bukti')<div class="mt-2 text-sm text-rose-600">{{ $message }}</div>@enderror
                @error('jurnal')<div class="mt-2 text-sm text-rose-600">{{ $message }}</div>@enderror
            </div>

            {{-- Footer buttons --}}
            <div class="flex justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                <flux:button variant="filled" wire:click="simpan">Simpan Draft</flux:button>
                @if ($bolehPost)
                    <flux:button variant="primary" wire:click="simpanDanPost" :disabled="!$this->isBalanced">
                        Simpan & Posting
                    </flux:button>
                @endif
            </div>
        </div>
    </flux:modal>

    {{-- MODAL PILIH REKANAN --}}
    {{-- Sengaja disejajarkan dengan form-jurnal, bukan di dalamnya, supaya tidak ikut
         terpotong wadah tabel yang punya scroll sendiri. --}}
    <x-rekanan-modal
        :kategori-list="$rekananKategoriList"
        :kategori-aktif="$rekananKategori"
        :halaman-ini="$rekananHalamanIni"
        :jumlah="$rekananJumlah"
        :dari-nomor="$rekananDariNomor"
        :halaman-aktif="$rekananHalamanAktif"
        :total-halaman="$rekananTotalHalaman"
    />

    {{-- MODAL BERKAS PENDUKUNG --}}
    <x-lampiran-modal
        :jurnal="$lampiranJurnal"
        :daftar="$lampiranDaftar"
        :preview="$lampiranPreview"
        :boleh-kelola="$bolehKelolaLampiran"
        :hapus-id="$hapusLampiranId"
    />

    {{-- MODAL VIEW DETAIL (read-only) --}}
    <flux:modal name="view-jurnal" @class(['max-w-4xl'])>
        @if ($viewJurnal)
            <div class="space-y-4">
                <div class="flex items-start justify-between">
                    <div>
                        <flux:heading size="lg">Detail Jurnal — {{ $viewJurnal->no_bukti }}</flux:heading>
                        <flux:subheading>
                            {{ $viewJurnal->tanggal->translatedFormat('d F Y') }} ·
                            @if ($viewJurnal->status === 'posted')
                                <span class="text-emerald-600">Posted</span>
                            @else
                                <span class="text-amber-600">Draft</span>
                            @endif
                        </flux:subheading>
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-3 rounded-lg bg-zinc-50 p-4 text-sm sm:grid-cols-2 dark:bg-zinc-800/40">
                    <div>
                        <div class="text-xs text-zinc-500">Tanggal</div>
                        <div class="font-medium">{{ $viewJurnal->tanggal->translatedFormat('d F Y') }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-zinc-500">No Bukti</div>
                        <div class="font-mono font-medium">{{ $viewJurnal->no_bukti }}</div>
                    </div>
                    <div class="sm:col-span-2">
                        <div class="text-xs text-zinc-500">Keterangan</div>
                        <div>{{ $viewJurnal->keterangan ?: '—' }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-zinc-500">Dibuat oleh</div>
                        <div>{{ $viewJurnal->createdBy?->name ?? '—' }} · {{ $viewJurnal->created_at->translatedFormat('d M Y H:i') }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-zinc-500">Posted oleh</div>
                        <div>
                            @if ($viewJurnal->posted_at)
                                {{ $viewJurnal->postedBy?->name ?? '—' }} · {{ $viewJurnal->posted_at->translatedFormat('d M Y H:i') }}
                            @else
                                <span class="italic text-zinc-400">Belum diposting</span>
                            @endif
                        </div>
                    </div>
                </div>

                {{-- Detail table --}}
                <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                    <table class="w-full text-sm">
                        <thead class="bg-zinc-50 dark:bg-zinc-800">
                            <tr class="text-left text-xs uppercase text-zinc-500 dark:text-zinc-400">
                                <th class="px-3 py-2 font-semibold">Kode Akun</th>
                                <th class="px-3 py-2 font-semibold">Rekanan</th>
                                <th class="px-3 py-2 text-right font-semibold">Debet</th>
                                <th class="px-3 py-2 text-right font-semibold">Kredit</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                            @foreach ($viewJurnal->detail as $d)
                                <tr>
                                    <td class="px-3 py-2">
                                        <span class="font-mono text-xs text-zinc-500">{{ $d->coa->kode }}</span>
                                        <span class="ml-2">{{ $d->coa->nama }}</span>
                                    </td>
                                    <td class="px-3 py-2 text-xs">
                                        @php
                                            // Relasi sudah di-eager-load, jadi tidak jadi query per baris
                                            $labelRekanan = \App\Support\RekananPilihan::labelDari($d->rekanan);
                                        @endphp
                                        @if ($labelRekanan)
                                            {{ $labelRekanan }}
                                        @else
                                            <span class="text-zinc-400">&mdash;</span>
                                        @endif
                                    </td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">
                                        {{ $d->debet > 0 ? number_format((float) $d->debet, 0, ',', '.') : '-' }}
                                    </td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">
                                        {{ $d->kredit > 0 ? number_format((float) $d->kredit, 0, ',', '.') : '-' }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="border-t-2 border-zinc-300 bg-zinc-50 font-bold dark:border-zinc-600 dark:bg-zinc-800">
                            <tr>
                                <td colspan="2" class="px-3 py-2 text-right uppercase">TOTAL</td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">
                                    {{ number_format((float) $viewJurnal->detail->sum('debet'), 0, ',', '.') }}
                                </td>
                                <td class="px-3 py-2 text-right font-mono tabular-nums">
                                    {{ number_format((float) $viewJurnal->detail->sum('kredit'), 0, ',', '.') }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                @if ($viewJurnal->reversed_from_jurnal_id)
                    <div class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm dark:border-blue-900/40 dark:bg-blue-950/30">
                        <flux:icon.information-circle class="inline size-4 text-blue-600" />
                        Jurnal ini adalah <strong>reversal</strong> dari jurnal ID #{{ $viewJurnal->reversed_from_jurnal_id }}.
                    </div>
                @endif

                <div class="flex justify-end border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost">Tutup</flux:button></flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>

    {{-- MODAL KONFIRMASI (post/reverse/hapus) --}}
    <flux:modal name="confirm-jurnal" @class(['max-w-md'])>
        @php
            $confirmMap = [
                'post' => ['icon' => 'check-circle', 'color' => 'emerald',
                    'title' => 'Posting Jurnal', 'action_label' => 'Posting',
                    'desc' => 'Setelah diposting, jurnal ini akan muncul di Buku Besar & laporan. TIDAK bisa diedit lagi (kalau salah, harus dibuat jurnal reversal).'],
                'reverse' => ['icon' => 'arrow-uturn-left', 'color' => 'amber',
                    'title' => 'Reverse Jurnal', 'action_label' => 'Buat Reversal',
                    'desc' => 'Akan dibuat jurnal pembalik baru (debet↔kredit tertukar) sebagai koreksi. Jurnal asli tetap ada di sistem.'],
                'hapus' => ['icon' => 'trash', 'color' => 'rose',
                    'title' => 'Hapus Jurnal Draft', 'action_label' => 'Hapus',
                    'desc' => 'Jurnal draft ini akan dihapus permanen dari sistem. Aksi ini tidak bisa dibatalkan.'],
            ];
            $c = $confirmMap[$confirmAction ?? 'post'] ?? $confirmMap['post'];
        @endphp
        <div class="space-y-4">
            <div class="flex items-start gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-{{ $c['color'] }}-100 text-{{ $c['color'] }}-600 dark:bg-{{ $c['color'] }}-950/40 dark:text-{{ $c['color'] }}-400">
                    <flux:icon name="{{ $c['icon'] }}" class="size-5" />
                </div>
                <div>
                    <flux:heading size="lg">{{ $c['title'] }}</flux:heading>
                    <flux:subheading>Jurnal: <span class="font-mono font-semibold">{{ $confirmJurnalLabel }}</span></flux:subheading>
                </div>
            </div>
            <p class="text-sm text-zinc-600 dark:text-zinc-400">{{ $c['desc'] }}</p>
            <div class="flex justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                <flux:button variant="{{ $confirmAction === 'hapus' ? 'danger' : 'primary' }}" wire:click="executeConfirm">
                    {{ $c['action_label'] }}
                </flux:button>
            </div>
        </div>
    </flux:modal>

    <flux:modal name="posting-massal" @class(['max-w-md'])>
        <div class="space-y-4">
            <div class="flex items-start gap-3">
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-600 dark:bg-emerald-950/40 dark:text-emerald-400">
                    <flux:icon name="check-circle" class="size-5" />
                </div>
                <div>
                    <flux:heading size="lg">Posting {{ number_format($konfirmJumlah) }} jurnal sekaligus</flux:heading>
                    <flux:subheading>Total debet Rp {{ number_format($konfirmNilai, 0, ',', '.') }}</flux:subheading>
                </div>
            </div>
            <p class="text-sm text-zinc-600 dark:text-zinc-400">
                @if ($postingMassal === 'saringan')
                    Semua jurnal draft {{ $filterFrom || $filterTo ? 'tanggal '.($filterFrom ? \Carbon\Carbon::parse($filterFrom)->format('d/m/Y') : 'awal').' – '.($filterTo ? \Carbon\Carbon::parse($filterTo)->format('d/m/Y') : 'sekarang') : 'dari semua tanggal' }}{{ $search !== '' ? ' yang cocok dengan “'.$search.'”' : '' }} akan diposting.
                @else
                    Jurnal draft yang dicentang akan diposting.
                @endif
                Setelah diposting, jurnal masuk Buku Besar dan laporan, dan tidak bisa diedit lagi — koreksinya lewat Reverse.
            </p>
            <div class="flex justify-end gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                <flux:button variant="primary" wire:click="jalankanPostingMassal" wire:loading.attr="disabled" wire:target="jalankanPostingMassal">
                    Posting {{ number_format($konfirmJumlah) }} jurnal
                </flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Alpine components --}}
    @script
    <script>
        // Format thousand separator input (rupiah)
        Alpine.data('rupiahInput', () => ({
            display: '',
            wireProp: null,
            init(prop) {
                // Alpine juga memanggil init() sendiri tanpa argumen; yang dipakai panggilan dari x-init.
                if (! prop) return;
                this.wireProp = prop;
                this.display = this.format(this.$wire.get(prop));
                // Form dipakai bergantian untuk jurnal baru dan edit, dan barisnya bisa dihapus:
                // tampilan mengikuti nilai di server, kecuali saat sedang diketik.
                this.$watch(() => this.$wire.get(prop), (v) => {
                    if (! this.$el.contains(document.activeElement)) this.display = this.format(v);
                });
            },
            format(v) {
                if (v === null || v === undefined || v === '') return '';
                // Parse: strip semua kecuali digit
                const digits = String(v).replace(/[^\d]/g, '');
                if (! digits) return '';
                // Format dengan titik tiap 3 digit dari belakang
                return digits.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
            },
            onInput(e) {
                const digits = e.target.value.replace(/[^\d]/g, '');
                this.display = this.format(digits);
                this.$wire.set(this.wireProp, digits);
            },
        }));

    </script>
    @endscript
</section>
