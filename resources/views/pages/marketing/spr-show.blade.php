<?php

use App\Models\Master\BiayaTambahanRealisasi;
use App\Models\Master\PromoPenjualan;
use App\Models\Master\Spr;
use App\Models\Master\SprRealisasiPembayaran;
use App\Services\PromoPenjualanService;
use App\Support\BankPengirim;
use App\Support\BusinessActivityLogger;
use App\Support\FileOptimizer;
use Barryvdh\DomPDF\Facade\Pdf;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

new #[Title('Detail SPR')] class extends Component
{
    use WithFileUploads;

    public Spr $spr;

    #[Url(as: 'tab', except: 'spr')]
    public string $activeTab = 'spr';

    // Modal Tambah Transaksi (realisasi UM — jumlah bebas, auto FIFO alokasi)
    public ?string $trxTanggal = null;

    public string $trxJumlah = '0';

    public string $trxMetode = 'transfer';

    /** Bank pengirim konsumen (Master Bank), sejak 24 Des 2026. */
    public string $trxBankId = '';

    public ?string $trxKeterangan = null;

    // Modal Edit Realisasi UM (koreksi kwitansi yg sudah tercatat)
    public ?int $editRealisasiId = null;

    public ?string $editRealisasiTanggal = null;

    public string $editRealisasiJumlah = '0';

    public string $editRealisasiMetode = 'transfer';

    public string $editRealisasiBankId = '';

    /** Metode tersimpan sebelum dikoreksi — tunai lama boleh dipertahankan. */
    public ?string $editRealisasiMetodeAwal = null;

    public ?string $editRealisasiKeterangan = null;

    /** Realisasi yang sedang dikonfirmasi penghapusannya. */
    public ?int $hapusRealisasiId = null;

    public ?string $hapusRealisasiRingkasan = null;

    public ?string $hapusRealisasiAlasan = null;

    // ── Biaya Pinalti (ganti nama, pindah kavling) — seluruhnya diisi Admin Sales ──
    public ?int $pinaltiEditId = null;

    public string $pinaltiJenis = 'ganti_nama';

    public ?string $pinaltiTanggal = null;

    public string $pinaltiJumlah = '';

    public string $pinaltiMetode = 'transfer';

    public string $pinaltiBankId = '';

    public ?string $pinaltiMetodeAwal = null;

    public ?string $pinaltiKeterangan = null;

    public ?int $pinaltiHapusId = null;

    public ?string $pinaltiHapusRingkasan = null;

    public ?string $pinaltiHapusAlasan = null;

    // Upload dokumen SPR ttd + meterai dari customer
    public $dokumenSignedFile = null;

    // ── Modal Biaya Tambahan (form input realisasi) ──
    public ?int $btEditId = null;

    public ?string $btTanggal = null;

    public string $btNomorKuitansi = '';

    public string $btJumlah = '0';

    public string $btMetode = 'transfer';

    public string $btBankId = '';

    public ?string $btMetodeAwal = null;

    public ?string $btKeterangan = null;

    // Modal Refund Semua (SPR cancelled)
    public ?string $btRefundTanggal = null;

    public ?string $btRefundKeterangan = null;

    /**
     * Penandaan akad — sementara di sini supaya Admin Sales bisa mengejar akad yang
     * sudah terjadi tapi belum tercatat. Begitu modul Rencana Akad dipakai, penandaan
     * pindah ke sana (Admin KPR) dan bagian ini tinggal dimatikan.
     */
    public string $tglAkadInput = '';

    // Modal confirm hapus
    public ?int $btDeleteId = null;

    public string $btDeleteLabel = '';

    private function bolehTandaiAkad(): bool
    {
        return (bool) Auth::user()?->can('spr.akad');
    }

    public function openTandaiAkad(): void
    {
        abort_unless($this->bolehTandaiAkad(), 403);

        $this->tglAkadInput = $this->spr->tgl_akad?->toDateString() ?? now()->toDateString();
        $this->resetErrorBag();
        Flux::modal('tandai-akad')->show();
    }

    /** Tanggal akad terisi = SPR dianggap sudah akad. */
    public function tandaiAkad(): void
    {
        abort_unless($this->bolehTandaiAkad(), 403);

        $this->validate([
            'tglAkadInput' => ['required', 'date', 'before_or_equal:today'],
        ], [
            'tglAkadInput.before_or_equal' => 'Tanggal akad tidak boleh di masa depan.',
        ], ['tglAkadInput' => 'tanggal akad']);

        if (! in_array($this->spr->status, ['approved', 'akad'], true)) {
            Flux::toast(variant: 'danger', text: 'Hanya SPR yang sudah disetujui bisa ditandai akad.');

            return;
        }

        $this->spr->update([
            'tgl_akad' => $this->tglAkadInput,
            'status' => 'akad',
        ]);

        BusinessActivityLogger::sprAkad($this->spr->fresh());

        Flux::modal('tandai-akad')->close();
        $this->loadSpr($this->spr->id);
        Flux::toast(variant: 'success', text: 'SPR ditandai sudah akad.');
    }

    /** Batalkan penandaan — untuk membetulkan salah input, bukan membatalkan akadnya. */
    public function batalkanTandaAkad(): void
    {
        abort_unless($this->bolehTandaiAkad(), 403);

        if ($this->spr->status !== 'akad') {
            return;
        }

        $this->spr->update(['tgl_akad' => null, 'status' => 'approved']);

        Flux::modal('tandai-akad')->close();
        $this->loadSpr($this->spr->id);
        Flux::toast(variant: 'success', text: 'Penandaan akad dibatalkan.');
    }

    public function mount(int $id): void
    {
        $this->loadSpr($id);
    }

    // ── Promo susulan ──────────────────────────────────
    public ?int $promoPilihId = null;

    public string $promoAlasan = '';

    /** Promo yang akan dilepas — satu SPR bisa membawa lebih dari satu promo. */
    public ?int $promoLepasId = null;

    /**
     * Promo yang bisa dilampirkan susulan: aktif, di proyek unit ini, masa
     * berlakunya mencakup tanggal UTJ SPR, dan belum terpasang di SPR ini. Promo
     * booking fee tidak ditawarkan bila SPR sudah mendapat potongan booking fee.
     */
    private function promoTersedia()
    {
        $tgl = app(PromoPenjualanService::class)->tanggalAcuan($this->spr);

        if (! $tgl || ! $this->spr->rumah) {
            return collect();
        }

        $terpasang = $this->spr->daftarPromo->pluck('promo_penjualan_id');
        $adaPotonganBf = (float) $this->spr->promo_potongan_utj > 0;

        return PromoPenjualan::where('proyek_id', $this->spr->rumah->proyek_id)
            ->berlakuPada($tgl)
            ->get()
            ->filter(fn (PromoPenjualan $p) => $p->mencakup($this->spr->rumah)
                && ! $terpasang->contains($p->id)
                && ! ($adaPotonganBf && $p->jenis !== 'um'))
            ->values();
    }

    /** Pilihan di modal promo susulan — hanya dihitung bagi yang berhak. */
    public function getDaftarPromoProperty()
    {
        return Auth::user()?->can('promo.kelola') && $this->spr->status !== 'cancelled'
            ? $this->promoTersedia()
            : collect();
    }

    public function bukaLepasPromo(int $promoId): void
    {
        abort_unless(Auth::user()?->can('promo.kelola'), 403);

        $this->promoLepasId = $promoId;
        $this->promoAlasan = '';
        $this->resetErrorBag();
        Flux::modal('promo-lepas')->show();
    }

    public function bukaPromo(): void
    {
        abort_unless(Auth::user()?->can('promo.kelola'), 403);

        $this->promoPilihId = $this->promoTersedia()->first()?->id;
        $this->promoAlasan = '';
        $this->resetErrorBag();
        Flux::modal('promo-susulan')->show();
    }

    public function lampirkanPromo(): void
    {
        abort_unless(Auth::user()?->can('promo.kelola'), 403);

        $this->validate([
            'promoPilihId' => ['required', 'integer'],
            'promoAlasan' => ['required', 'string', 'min:5', 'max:255'],
        ], [], ['promoPilihId' => 'promo', 'promoAlasan' => 'alasan']);

        $promo = $this->promoTersedia()->firstWhere('id', $this->promoPilihId);

        if (! $promo) {
            $this->addError('promoPilihId', 'Promo ini tidak berlaku untuk SPR ini.');

            return;
        }

        try {
            app(PromoPenjualanService::class)->lampirkan($this->spr, $promo, trim($this->promoAlasan), Auth::id());
        } catch (ValidationException $e) {
            $this->addError('promoPilihId', collect($e->errors())->flatten()->first());

            return;
        }

        Flux::modal('promo-susulan')->close();
        $this->loadSpr($this->spr->id);
        Flux::toast(variant: 'success', text: 'Promo dilampirkan. Termin terakhir yang belum dibayar sudah disesuaikan.');
    }

    public function lepasPromo(): void
    {
        abort_unless(Auth::user()?->can('promo.kelola'), 403);

        $this->validate(['promoAlasan' => ['required', 'string', 'min:5', 'max:255']], [], ['promoAlasan' => 'alasan']);

        app(PromoPenjualanService::class)->lepas($this->spr, trim($this->promoAlasan), Auth::id(), $this->promoLepasId);

        Flux::modal('promo-lepas')->close();
        $this->promoAlasan = '';
        $this->promoLepasId = null;
        $this->loadSpr($this->spr->id);
        Flux::toast(variant: 'success', text: 'Promo dilepas.');
    }

    private function loadSpr(int $id): void
    {
        $this->spr = Spr::with([
            'prospectCustomer.tempatKerja',
            'prospectCustomer.bank',
            'rumah.tipeRumah',
            'rumah.proyek',
            'rumah.virtualAccount.bank',
            'rumah.biayaTambahanRealisasi.inputBy',
            'rumah.biayaTambahanRealisasi.refundedBy',
            'rumah.biayaTambahanRealisasi.bank',
            'sales',
            'bankKpr',
            'utjConfirmedBy',
            'approvedBy',
            'pmApprovedBy',
            'dokumenSignedBy',
            'terminPembayaran',
            'promoPenjualan',
            'daftarPromo.promoPenjualan',
            'realisasiPembayaran.inputBy',
            'realisasiPembayaran.bank',
            'switchedFromSpr.rumah',
            'switchedToSpr.rumah',
            'pemberkasan',
        ])->findOrFail($id);
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = in_array($tab, ['spr', 'rincian'], true) ? $tab : 'spr';
    }

    public function printPdf()
    {
        abort_unless(Auth::user()?->can('spr.cetak'), 403);

        if ($this->spr->status !== 'approved') {
            Flux::toast(variant: 'warning', text: 'Hanya SPR berstatus Disetujui yang bisa dicetak.');

            return null;
        }

        if (! $this->spr->pm_approved_at) {
            Flux::toast(variant: 'warning', text: 'SPR belum disetujui Project Manager. Cetak dinonaktifkan sampai persetujuan selesai.');

            return null;
        }

        $pdf = Pdf::loadView('exports.spr-print', ['spr' => $this->spr])
            ->setPaper('a4', 'portrait');

        $filename = str_replace('/', '-', $this->spr->nomor_spr).'.pdf';

        return response()->streamDownload(
            fn () => print ($pdf->output()),
            $filename,
        );
    }

    /**
     * Metode yang boleh disimpan: Bank Transfer saja (Cash dinonaktifkan 24 Des 2026),
     * kecuali data lama yang memang tercatat tunai/cash sedang dikoreksi.
     */
    private function metodeBoleh(?string $awal): string
    {
        return BankPengirim::METODE_BARU.(in_array($awal, ['tunai', 'cash'], true) ? ','.$awal : '');
    }

    public function openTambahTransaksi(): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        $this->reset(['trxTanggal', 'trxJumlah', 'trxMetode', 'trxBankId', 'trxKeterangan']);
        $this->trxTanggal = now()->format('Y-m-d');
        $this->trxMetode = 'transfer';
        $this->resetErrorBag();
        Flux::modal('tambah-transaksi')->show();
    }

    /** Upload dokumen SPR yang sudah TTD + tempel meterai oleh customer. */
    public function uploadDokumenSigned(): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        $this->validate([
            'dokumenSignedFile' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        // Hapus file lama kalau ada
        if ($this->spr->dokumen_signed_path && Storage::disk('public')->exists($this->spr->dokumen_signed_path)) {
            Storage::disk('public')->delete($this->spr->dokumen_signed_path);
        }

        $path = FileOptimizer::storeOptimized($this->dokumenSignedFile, 'spr-signed');

        $this->spr->update([
            'dokumen_signed_path' => $path,
            'dokumen_signed_at' => now(),
            'dokumen_signed_by_user_id' => Auth::id(),
        ]);

        $this->dokumenSignedFile = null;
        $this->loadSpr($this->spr->id);
        Flux::toast(text: __('Dokumen SPR ber-TTD & meterai berhasil di-upload.'), variant: 'success');
    }

    /** Hapus dokumen SPR TTD (kalau salah upload). */
    public function hapusDokumenSigned(): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        if ($this->spr->dokumen_signed_path && Storage::disk('public')->exists($this->spr->dokumen_signed_path)) {
            Storage::disk('public')->delete($this->spr->dokumen_signed_path);
        }
        $this->spr->update([
            'dokumen_signed_path' => null,
            'dokumen_signed_at' => null,
            'dokumen_signed_by_user_id' => null,
        ]);
        $this->loadSpr($this->spr->id);
        Flux::toast(text: __('Dokumen dihapus.'), variant: 'success');
    }

    /**
     * Prefill jumlah = sisa UM (customer lunas semua sisanya).
     */
    public function prefillLunas(): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        $totalUmDibayar = (float) $this->spr->realisasiPembayaran->where('jenis', 'um')->sum('jumlah');
        $sisaUm = max(0, $this->spr->umKonsumen() - $totalUmDibayar);
        $this->trxJumlah = (string) $sisaUm;
    }

    public function saveTransaksi(): void
    {
        // Input realisasi = tugas Keuangan; yang lain (Direktur, PM, Admin) hanya melihat.
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        // Komersial: UM langsung ke bank, bukan ke developer. Block realisasi UM.
        if ($this->spr->kategori === 'komersial') {
            Flux::toast(variant: 'danger', text: 'SPR komersial tidak menerima realisasi UM ke developer.');

            return;
        }

        $validated = $this->validate([
            'trxTanggal' => ['required', 'date'],
            'trxJumlah' => ['required', 'numeric', 'min:1'],
            'trxMetode' => ['required', 'in:'.BankPengirim::METODE_BARU],
            'trxBankId' => ['required', 'integer', 'exists:bank,id'],
            'trxKeterangan' => ['nullable', 'string', 'max:500'],
        ], [
            'trxBankId.required' => 'Pilih bank pengirim konsumen.',
        ], [
            'trxTanggal' => 'tanggal transaksi',
            'trxJumlah' => 'jumlah transaksi',
            'trxMetode' => 'metode pembayaran',
            'trxBankId' => 'bank pengirim',
        ]);

        // Jumlah dicatat apa adanya, TIDAK dipotong ke sisa UM.
        //
        // Sebelumnya kelebihan bayar dipangkas diam-diam: bayar 3 juta saat sisa 2,5 juta
        // tersimpan jadi 2,5 juta, dan 500 ribu yang benar-benar masuk hilang dari catatan.
        // Padahal kelebihan itu hak refund konsumen — kalau tidak tercatat, tidak ada yang
        // tahu ada uang yang mesti dikembalikan.
        $totalUmDibayar = (float) $this->spr->realisasiPembayaran->where('jenis', 'um')->sum('jumlah');

        $jumlah = (float) $validated['trxJumlah'];
        $lebih = max(0, ($totalUmDibayar + $jumlah) - $this->spr->umKonsumen());

        // Wrap DB::transaction supaya lockForUpdate di generateNextNomor efektif
        // (mencegah race condition pada nomor kwitansi saat concurrent insert).
        $realisasi = DB::transaction(function () use ($validated, $jumlah) {
            return SprRealisasiPembayaran::create([
                'spr_id' => $this->spr->id,
                'jenis' => 'um',
                'tanggal_bayar' => $validated['trxTanggal'],
                'jumlah' => $jumlah,
                'nomor_kwitansi' => SprRealisasiPembayaran::generateNextNomor(),
                'metode' => $validated['trxMetode'],
                'bank_id' => (int) $validated['trxBankId'],
                'keterangan' => $validated['trxKeterangan'] ?: null,
                'input_by_user_id' => Auth::id(),
            ]);
        });

        $realisasi->load('spr.prospectCustomer');
        BusinessActivityLogger::realisasiCreated($realisasi);

        Flux::modal('tambah-transaksi')->close();
        $this->loadSpr($this->spr->id);

        Flux::toast(
            variant: $lebih > 0 ? 'warning' : 'success',
            text: $lebih > 0
                ? 'Realisasi UM Rp '.number_format($jumlah, 0, ',', '.').' tercatat. Kelebihan bayar Rp '.number_format($lebih, 0, ',', '.').' — perlu dikembalikan ke konsumen.'
                : 'Realisasi UM Rp '.number_format($jumlah, 0, ',', '.').' tercatat.',
        );
    }

    public function openEditRealisasi(int $id): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        $r = SprRealisasiPembayaran::where('spr_id', $this->spr->id)
            ->where('jenis', 'um')
            ->findOrFail($id);

        $this->editRealisasiId = $r->id;
        $this->editRealisasiTanggal = $r->tanggal_bayar?->format('Y-m-d');
        $this->editRealisasiJumlah = (string) (int) (float) $r->jumlah;
        $this->editRealisasiMetode = $r->metode ?: 'transfer';
        $this->editRealisasiMetodeAwal = $this->editRealisasiMetode;
        $this->editRealisasiBankId = $r->bank_id ? (string) $r->bank_id : '';
        $this->editRealisasiKeterangan = $r->keterangan;
        $this->resetErrorBag();
        Flux::modal('edit-realisasi')->show();
    }

    public function saveEditRealisasi(): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        $validated = $this->validate([
            'editRealisasiTanggal' => ['required', 'date'],
            'editRealisasiJumlah' => ['required', 'numeric', 'min:1'],
            'editRealisasiMetode' => ['required', 'in:'.$this->metodeBoleh($this->editRealisasiMetodeAwal)],
            'editRealisasiBankId' => ['nullable', 'required_if:editRealisasiMetode,transfer', 'integer', 'exists:bank,id'],
            'editRealisasiKeterangan' => ['nullable', 'string', 'max:500'],
        ], [
            'editRealisasiBankId.required_if' => 'Pilih bank pengirim konsumen.',
        ], [
            'editRealisasiTanggal' => 'tanggal',
            'editRealisasiJumlah' => 'jumlah',
            'editRealisasiMetode' => 'metode pembayaran',
            'editRealisasiBankId' => 'bank pengirim',
        ]);

        $r = SprRealisasiPembayaran::where('spr_id', $this->spr->id)
            ->where('jenis', 'um')
            ->findOrFail($this->editRealisasiId);

        $newJumlah = (float) $validated['editRealisasiJumlah'];

        // Melebihi kewajiban UM TIDAK ditolak — kelebihan bayar itu kejadian nyata dan
        // jadi hak refund konsumen. Yang dilakukan cuma memberi tahu, bukan menghalangi.
        $totalUmLain = (float) SprRealisasiPembayaran::where('spr_id', $this->spr->id)
            ->where('jenis', 'um')
            ->where('id', '!=', $r->id)
            ->sum('jumlah');
        $lebihSetelahEdit = max(0, ($totalUmLain + $newJumlah) - $this->spr->umKonsumen());

        $old = [
            'tanggal_bayar' => $r->tanggal_bayar?->format('Y-m-d'),
            'jumlah' => (float) $r->jumlah,
            'metode' => $r->metode,
            'bank' => $r->bank?->nama,
            'keterangan' => $r->keterangan,
        ];

        $r->update([
            'tanggal_bayar' => $validated['editRealisasiTanggal'],
            'jumlah' => $newJumlah,
            'metode' => $validated['editRealisasiMetode'],
            'bank_id' => $validated['editRealisasiMetode'] === 'transfer' ? (int) $validated['editRealisasiBankId'] : null,
            'keterangan' => $validated['editRealisasiKeterangan'] ?: null,
        ]);

        BusinessActivityLogger::realisasiUpdated($r, $old);

        Flux::modal('edit-realisasi')->close();
        $this->loadSpr($this->spr->id);
        $this->reset(['editRealisasiId', 'editRealisasiTanggal', 'editRealisasiJumlah', 'editRealisasiMetode', 'editRealisasiBankId', 'editRealisasiMetodeAwal', 'editRealisasiKeterangan']);

        Flux::toast(
            variant: $lebihSetelahEdit > 0 ? 'warning' : 'success',
            text: $lebihSetelahEdit > 0
                ? 'Realisasi kwitansi '.$r->nomor_kwitansi.' diperbarui. Kelebihan bayar Rp '.number_format($lebihSetelahEdit, 0, ',', '.').' — perlu dikembalikan ke konsumen.'
                : 'Realisasi kwitansi '.$r->nomor_kwitansi.' diperbarui.',
        );
    }

    public function openHapusRealisasi(int $id): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        $r = SprRealisasiPembayaran::where('spr_id', $this->spr->id)
            ->where('jenis', 'um')
            ->findOrFail($id);

        $this->hapusRealisasiId = $r->id;
        $this->hapusRealisasiRingkasan = sprintf(
            'Kwitansi %s · Rp %s · %s',
            $r->nomor_kwitansi ?: '(tanpa nomor)',
            number_format((float) $r->jumlah, 0, ',', '.'),
            $r->tanggal_bayar?->format('d/m/Y') ?? '-'
        );
        $this->hapusRealisasiAlasan = null;
        $this->resetErrorBag();
        Flux::modal('hapus-realisasi')->show();
    }

    /**
     * Hapus satu baris realisasi UM yang salah input.
     *
     * Hanya UM yang boleh dihapus — baris BF/UTJ tertaut ke kolom utj_* di SPR dan
     * menghapusnya akan membuat data booking fee tidak sinkron. Untuk itu pakai
     * pembatalan SPR, bukan penghapusan baris.
     */
    public function hapusRealisasi(): void
    {
        abort_unless(Auth::user()?->can('pembayaran.kelola'), 403);

        $this->validate([
            'hapusRealisasiAlasan' => ['required', 'string', 'min:3', 'max:500'],
        ], [], ['hapusRealisasiAlasan' => 'alasan penghapusan']);

        $r = SprRealisasiPembayaran::where('spr_id', $this->spr->id)
            ->where('jenis', 'um')
            ->findOrFail($this->hapusRealisasiId);

        $nomor = $r->nomor_kwitansi;

        // Catat dulu selagi barisnya masih ada — sesudah delete, isinya tidak bisa dibaca lagi.
        BusinessActivityLogger::realisasiDeleted($r, $this->hapusRealisasiAlasan);

        $r->delete();

        Flux::modal('hapus-realisasi')->close();
        $this->loadSpr($this->spr->id);
        $this->reset(['hapusRealisasiId', 'hapusRealisasiRingkasan', 'hapusRealisasiAlasan']);

        Flux::toast(variant: 'success', text: 'Realisasi kwitansi '.($nomor ?: '(tanpa nomor)').' dihapus.');
    }

    // ───────────────────────── Biaya Pinalti ─────────────────────────

    /**
     * Admin Sales mencatat biaya pinalti konsumen di SPR yang masih berjalan. SPR yang
     * sudah dipindah ke unit lain dicatat di SPR barunya — realisasinya ikut pindah.
     */
    private function bolehKelolaPinalti(): bool
    {
        return (bool) Auth::user()?->can('biayatambahan.kelola')
            && $this->spr->status !== 'cancelled'
            && ! $this->spr->switched_to_spr_id;
    }

    private function pinaltiQuery()
    {
        return SprRealisasiPembayaran::where('spr_id', $this->spr->id)
            ->whereIn('jenis', array_keys(SprRealisasiPembayaran::JENIS_PINALTI));
    }

    public function openTambahPinalti(): void
    {
        abort_unless($this->bolehKelolaPinalti(), 403);

        $this->reset(['pinaltiEditId', 'pinaltiJenis', 'pinaltiJumlah', 'pinaltiMetode', 'pinaltiBankId', 'pinaltiMetodeAwal', 'pinaltiKeterangan']);
        $this->pinaltiTanggal = now()->format('Y-m-d');
        $this->resetErrorBag();
        Flux::modal('biaya-pinalti')->show();
    }

    public function openEditPinalti(int $id): void
    {
        abort_unless($this->bolehKelolaPinalti(), 403);

        $r = $this->pinaltiQuery()->findOrFail($id);
        $this->pinaltiEditId = $r->id;
        $this->pinaltiJenis = $r->jenis;
        $this->pinaltiTanggal = $r->tanggal_bayar?->format('Y-m-d');
        $this->pinaltiJumlah = (string) (int) $r->jumlah;
        $this->pinaltiMetode = $r->metode ?: 'transfer';
        $this->pinaltiMetodeAwal = $this->pinaltiMetode;
        $this->pinaltiBankId = $r->bank_id ? (string) $r->bank_id : '';
        $this->pinaltiKeterangan = $r->keterangan;
        $this->resetErrorBag();
        Flux::modal('biaya-pinalti')->show();
    }

    /** Nominal diketik Admin Sales; nomor kuitansi mengikuti seri kuitansi UM. */
    public function simpanPinalti(): void
    {
        abort_unless($this->bolehKelolaPinalti(), 403);

        $validated = $this->validate([
            'pinaltiJenis' => ['required', 'in:'.implode(',', array_keys(SprRealisasiPembayaran::JENIS_PINALTI))],
            'pinaltiTanggal' => ['required', 'date'],
            'pinaltiJumlah' => ['required', 'numeric', 'min:1'],
            'pinaltiMetode' => ['required', 'in:'.$this->metodeBoleh($this->pinaltiEditId ? $this->pinaltiMetodeAwal : null)],
            'pinaltiBankId' => ['nullable', 'required_if:pinaltiMetode,transfer', 'integer', 'exists:bank,id'],
            'pinaltiKeterangan' => ['nullable', 'string', 'max:500'],
        ], [
            'pinaltiBankId.required_if' => 'Pilih bank pengirim konsumen.',
        ], [
            'pinaltiJenis' => 'jenis biaya',
            'pinaltiTanggal' => 'tanggal bayar',
            'pinaltiJumlah' => 'nominal',
            'pinaltiMetode' => 'metode pembayaran',
            'pinaltiBankId' => 'bank pengirim',
        ]);

        $isi = [
            'jenis' => $validated['pinaltiJenis'],
            'tanggal_bayar' => $validated['pinaltiTanggal'],
            'jumlah' => (float) $validated['pinaltiJumlah'],
            'metode' => $validated['pinaltiMetode'],
            'bank_id' => $validated['pinaltiMetode'] === 'transfer' ? (int) $validated['pinaltiBankId'] : null,
            'keterangan' => $validated['pinaltiKeterangan'] ?: null,
        ];

        if ($this->pinaltiEditId) {
            $r = $this->pinaltiQuery()->findOrFail($this->pinaltiEditId);
            $lama = [
                'tanggal_bayar' => $r->tanggal_bayar?->toDateString(),
                'jumlah' => (float) $r->jumlah,
                'metode' => $r->metode,
                'bank' => $r->bank?->nama,
                'keterangan' => $r->keterangan,
            ];
            $r->update($isi);
            BusinessActivityLogger::realisasiUpdated($r, $lama);
            $pesan = 'Biaya pinalti kwitansi '.$r->nomor_kwitansi.' diperbarui.';
        } else {
            // Dalam transaksi supaya lockForUpdate di generateNextNomor mencegah nomor kembar.
            $r = DB::transaction(fn () => SprRealisasiPembayaran::create($isi + [
                'spr_id' => $this->spr->id,
                'nomor_kwitansi' => SprRealisasiPembayaran::generateNextNomor(),
                'input_by_user_id' => Auth::id(),
            ]));
            BusinessActivityLogger::realisasiCreated($r);
            $pesan = SprRealisasiPembayaran::JENIS_PINALTI[$r->jenis].' Rp '.number_format((float) $r->jumlah, 0, ',', '.')
                .' tercatat, kwitansi '.$r->nomor_kwitansi.'.';
        }

        Flux::modal('biaya-pinalti')->close();
        $this->reset(['pinaltiEditId', 'pinaltiJenis', 'pinaltiJumlah', 'pinaltiMetode', 'pinaltiBankId', 'pinaltiMetodeAwal', 'pinaltiKeterangan']);
        $this->loadSpr($this->spr->id);
        Flux::toast(variant: 'success', text: $pesan);
    }

    public function openHapusPinalti(int $id): void
    {
        abort_unless($this->bolehKelolaPinalti(), 403);

        $r = $this->pinaltiQuery()->findOrFail($id);
        $this->pinaltiHapusId = $r->id;
        $this->pinaltiHapusRingkasan = sprintf(
            '%s · Kwitansi %s · Rp %s · %s',
            SprRealisasiPembayaran::JENIS_PINALTI[$r->jenis],
            $r->nomor_kwitansi ?: '(tanpa nomor)',
            number_format((float) $r->jumlah, 0, ',', '.'),
            $r->tanggal_bayar?->format('d/m/Y') ?? '-'
        );
        $this->pinaltiHapusAlasan = null;
        $this->resetErrorBag();
        Flux::modal('hapus-pinalti')->show();
    }

    public function hapusPinalti(): void
    {
        abort_unless($this->bolehKelolaPinalti(), 403);

        $this->validate([
            'pinaltiHapusAlasan' => ['required', 'string', 'min:3', 'max:500'],
        ], [], ['pinaltiHapusAlasan' => 'alasan penghapusan']);

        $r = $this->pinaltiQuery()->findOrFail($this->pinaltiHapusId);
        $nomor = $r->nomor_kwitansi;

        BusinessActivityLogger::realisasiDeleted($r, $this->pinaltiHapusAlasan);
        $r->delete();

        Flux::modal('hapus-pinalti')->close();
        $this->reset(['pinaltiHapusId', 'pinaltiHapusRingkasan', 'pinaltiHapusAlasan']);
        $this->loadSpr($this->spr->id);
        Flux::toast(variant: 'success', text: 'Biaya pinalti kwitansi '.($nomor ?: '(tanpa nomor)').' dihapus.');
    }

    // ═══════════════ BIAYA TAMBAHAN UNIT ═══════════════

    public function openInputBiayaTambahan(): void
    {
        abort_unless(Auth::user()?->can('biayatambahan.kelola'), 403);
        $this->reset(['btEditId', 'btNomorKuitansi', 'btJumlah', 'btMetode', 'btBankId', 'btMetodeAwal', 'btKeterangan']);
        $this->btTanggal = now()->format('Y-m-d');
        $this->btMetode = BankPengirim::METODE_BARU;
        $sisa = (float) ($this->spr->rumah?->sisa_biaya_tambahan ?? 0);
        $this->btJumlah = (string) $sisa; // default = sisa yg belum lunas
        // Auto-fill nomor kuitansi berikutnya (cross-tabel UM + biaya tambahan — 1 buku fisik)
        $this->btNomorKuitansi = BiayaTambahanRealisasi::generateNextNomor();
        $this->resetErrorBag();
        Flux::modal('input-biaya-tambahan')->show();
    }

    public function openEditBiayaTambahan(int $id): void
    {
        abort_unless(Auth::user()?->can('biayatambahan.kelola'), 403);
        $r = BiayaTambahanRealisasi::findOrFail($id);
        if ($r->rumah_id !== $this->spr->rumah_id) {
            abort(403);
        }
        $this->btEditId = $r->id;
        $this->btTanggal = $r->tanggal_bayar->toDateString();
        $this->btNomorKuitansi = (string) $r->nomor_kuitansi;
        $this->btJumlah = (string) (float) $r->jumlah;
        $this->btMetode = $r->metode;
        $this->btMetodeAwal = $r->metode;
        $this->btBankId = $r->bank_id ? (string) $r->bank_id : '';
        $this->btKeterangan = $r->keterangan;
        $this->resetErrorBag();
        Flux::modal('input-biaya-tambahan')->show();
    }

    public function saveBiayaTambahan(): void
    {
        abort_unless(Auth::user()?->can('biayatambahan.kelola'), 403);
        $validated = $this->validate([
            'btTanggal' => ['required', 'date'],
            'btNomorKuitansi' => ['required', 'string', 'max:50'],
            'btJumlah' => ['required', 'numeric', 'min:1'],
            'btMetode' => ['required', 'in:'.$this->metodeBoleh($this->btEditId ? $this->btMetodeAwal : null)],
            'btBankId' => ['nullable', 'required_if:btMetode,transfer', 'integer', 'exists:bank,id'],
            'btKeterangan' => ['nullable', 'string', 'max:500'],
        ], messages: [
            'btBankId.required_if' => 'Pilih bank pengirim konsumen.',
        ], attributes: [
            'btTanggal' => 'tanggal bayar',
            'btNomorKuitansi' => 'nomor kuitansi',
            'btJumlah' => 'jumlah',
            'btMetode' => 'metode',
            'btBankId' => 'bank pengirim',
            'btKeterangan' => 'keterangan',
        ]);

        if (! $this->spr->rumah_id) {
            Flux::toast(variant: 'danger', text: 'Unit tidak valid.');

            return;
        }

        // Dedup nomor kuitansi di buku biaya tambahan (terpisah dari buku UM)
        $dupQuery = BiayaTambahanRealisasi::where('nomor_kuitansi', $validated['btNomorKuitansi']);
        if ($this->btEditId) {
            $dupQuery->where('id', '!=', $this->btEditId);
        }
        if ($dupQuery->exists()) {
            $this->addError('btNomorKuitansi', "Nomor kuitansi {$validated['btNomorKuitansi']} sudah dipakai di realisasi biaya tambahan lain.");

            return;
        }

        $payload = [
            'rumah_id' => $this->spr->rumah_id,
            'spr_id' => $this->spr->id,
            'tanggal_bayar' => $validated['btTanggal'],
            'nomor_kuitansi' => $validated['btNomorKuitansi'],
            'jumlah' => (float) $validated['btJumlah'],
            'metode' => $validated['btMetode'],
            'bank_id' => $validated['btMetode'] === 'transfer' ? (int) $validated['btBankId'] : null,
            'keterangan' => $validated['btKeterangan'] ?: null,
            'input_by_user_id' => Auth::id(),
        ];

        if ($this->btEditId) {
            $r = BiayaTambahanRealisasi::findOrFail($this->btEditId);
            $sebelum = $this->nilaiBiayaTambahan($r);
            $r->update($payload);
            BusinessActivityLogger::biayaTambahan($r, 'dikoreksi', $this->bedaBiayaTambahan($sebelum, $this->nilaiBiayaTambahan($r->fresh())));
            $msg = "Realisasi biaya tambahan {$r->nomor_kuitansi} diperbarui.";
        } else {
            $r = BiayaTambahanRealisasi::create($payload);
            BusinessActivityLogger::biayaTambahan($r, 'dibayar');
            $msg = 'Realisasi biaya tambahan tersimpan.';
        }

        Flux::modal('input-biaya-tambahan')->close();
        $this->loadSpr($this->spr->id);
        $this->reset(['btEditId', 'btNomorKuitansi', 'btJumlah', 'btBankId', 'btMetodeAwal', 'btKeterangan']);
        Flux::toast(variant: 'success', text: $msg);
    }

    /** @return array<string, ?string> */
    private function nilaiBiayaTambahan(BiayaTambahanRealisasi $r): array
    {
        return [
            'Tanggal bayar' => $r->tanggal_bayar?->format('d/m/Y'),
            'Nomor kuitansi' => (string) $r->nomor_kuitansi,
            'Jumlah' => 'Rp '.number_format((float) $r->jumlah, 0, ',', '.'),
            'Metode' => $r->labelMetode(),
            'Keterangan' => $r->keterangan,
        ];
    }

    /**
     * @param  array<string, ?string>  $lama
     * @param  array<string, ?string>  $baru
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private function bedaBiayaTambahan(array $lama, array $baru): array
    {
        return collect($baru)
            ->filter(fn ($nilai, $label) => ($lama[$label] ?? null) !== $nilai)
            ->map(fn ($nilai, $label) => [$lama[$label] ?? null, $nilai])
            ->all();
    }

    public function openConfirmDeleteBiayaTambahan(int $id): void
    {
        abort_unless(Auth::user()?->can('biayatambahan.kelola'), 403);
        $r = BiayaTambahanRealisasi::findOrFail($id);
        if ($r->rumah_id !== $this->spr->rumah_id) {
            abort(403);
        }
        $this->btDeleteId = $r->id;
        $this->btDeleteLabel = "Kwitansi {$r->nomor_kuitansi} · Rp ".number_format((float) $r->jumlah, 0, ',', '.');
        Flux::modal('confirm-delete-biaya-tambahan')->show();
    }

    public function deleteBiayaTambahan(): void
    {
        abort_unless(Auth::user()?->can('biayatambahan.kelola'), 403);
        if (! $this->btDeleteId) {
            return;
        }
        $r = BiayaTambahanRealisasi::findOrFail($this->btDeleteId);
        if ($r->rumah_id !== $this->spr->rumah_id) {
            abort(403);
        }
        BusinessActivityLogger::biayaTambahan($r, 'dihapus');
        $r->delete();
        $this->reset(['btDeleteId', 'btDeleteLabel']);
        Flux::modal('confirm-delete-biaya-tambahan')->close();
        $this->loadSpr($this->spr->id);
        Flux::toast(variant: 'success', text: 'Realisasi biaya tambahan dihapus.');
    }

    public function openRefundBiayaTambahan(): void
    {
        abort_unless(Auth::user()?->can('biayatambahan.kelola'), 403);
        if ($this->spr->status !== 'cancelled') {
            Flux::toast(variant: 'warning', text: 'Refund hanya boleh untuk SPR yang sudah dibatalkan.');

            return;
        }
        $this->btRefundTanggal = now()->format('Y-m-d');
        $this->btRefundKeterangan = null;
        $this->resetErrorBag();
        Flux::modal('refund-biaya-tambahan')->show();
    }

    public function saveRefundBiayaTambahan(): void
    {
        abort_unless(Auth::user()?->can('biayatambahan.kelola'), 403);
        $validated = $this->validate([
            'btRefundTanggal' => ['required', 'date'],
            'btRefundKeterangan' => ['nullable', 'string', 'max:500'],
        ], attributes: [
            'btRefundTanggal' => 'tanggal refund',
            'btRefundKeterangan' => 'keterangan refund',
        ]);

        $belumRefund = BiayaTambahanRealisasi::where('rumah_id', $this->spr->rumah_id)
            ->where('spr_id', $this->spr->id)
            ->where('is_refunded', false);
        $jumlahKuitansi = (clone $belumRefund)->count();
        $totalRefund = (float) (clone $belumRefund)->sum('jumlah');

        BiayaTambahanRealisasi::where('rumah_id', $this->spr->rumah_id)
            ->where('spr_id', $this->spr->id)
            ->where('is_refunded', false)
            ->update([
                'is_refunded' => true,
                'refunded_at' => $validated['btRefundTanggal'],
                'refunded_by_user_id' => Auth::id(),
                'refund_keterangan' => $validated['btRefundKeterangan'] ?: 'SPR dibatalkan',
            ]);

        if ($jumlahKuitansi > 0) {
            BusinessActivityLogger::biayaTambahanDirefund($this->spr, $jumlahKuitansi, $totalRefund);
        }

        Flux::modal('refund-biaya-tambahan')->close();
        $this->loadSpr($this->spr->id);
        $this->reset(['btRefundTanggal', 'btRefundKeterangan']);
        Flux::toast(variant: 'success', text: 'Semua realisasi biaya tambahan telah di-refund.');
    }
}; ?>

@php
    $spr = $this->spr;

    // Kalau SPR ini sudah dipindah ke SPR baru (Pindah Kavling) → override realisasi
    // dengan kwitansi historis (yg dulu di SPR ini, sekarang link via switching_id).
    // Dilakukan di render (bukan di mount) supaya selalu fresh & lolos Livewire dehydrate.
    if ($spr->switched_to_spr_id) {
        $spr->setRelation('realisasiPembayaran', $spr->realisasiHistoris()->load('inputBy', 'bank'));
    }

    $prospect = $spr->prospectCustomer;
    $rumah = $spr->rumah;
    $tipe = $rumah?->tipeRumah;
    $proyek = $rumah?->proyek;
    $sales = $spr->sales;
    $termins = $spr->terminPembayaran->sortBy([['jenis', 'asc'], ['urutan', 'asc']])->values();
    [$badgeLabel, $badgeCls] = $spr->statusBadge();

    $alamatProspect = collect([
        $prospect?->alamat,
        $prospect?->kelurahan_nama ? 'Kelurahan '.$prospect->kelurahan_nama : null,
        $prospect?->kecamatan_nama ? 'Kec. '.$prospect->kecamatan_nama : null,
        $prospect?->kota_nama ? 'Dati II. '.$prospect->kota_nama : null,
        $prospect?->provinsi_nama ? 'Provinsi. '.$prospect->provinsi_nama : null,
    ])->filter()->implode(', ');

    $alamatKantor = $prospect?->tempatKerja?->alamat;

    // Sumber pembayaran = spr_realisasi_pembayaran (bukan lagi termin).
    // um_net sudah termasuk UTJ (booking fee = bagian dari UM). Sisa UM = um_net - total yang sudah masuk (UTJ + UM cicilan).
    $totalUmDibayar = (float) $spr->realisasiPembayaran->where('jenis', 'um')->sum('jumlah');
    $utjDibayar = (float) $spr->realisasiPembayaran->where('jenis', 'bf')->sum('jumlah');
    $totalDibayar = $totalUmDibayar + $utjDibayar;
    // Kewajiban konsumen = UM setelah promo (promo ditanggung developer).
    $kurangUm = max(0, $spr->umKonsumen() - $totalDibayar);
    // Kelebihan bayar harus ikut terlihat — itu jadi hak refund konsumen, dan kalau
    // cuma ditulis "Lunas" tidak ada yang tahu ada uang yang mesti dikembalikan.
    $lebihUm = max(0, $totalDibayar - $spr->umKonsumen());

    $fmt = fn ($n) => number_format((float) $n, 0, ',', '.');
@endphp

<section class="w-full">
    <div class="mx-auto max-w-screen-2xl px-4 py-6 sm:px-6 lg:px-8">

        {{-- HEADER --}}
        <div class="mb-5 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="flex items-start gap-3">
                <a href="{{ route('marketing.spr.list') }}" wire:navigate
                   class="mt-1 inline-flex h-9 w-9 items-center justify-center rounded-full border border-zinc-200 bg-white text-zinc-600 transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-300 dark:hover:bg-zinc-800"
                   title="{{ __('Kembali ke Data SPR') }}">
                    <flux:icon.arrow-left class="size-4" />
                </a>
                <div class="flex items-center gap-3">
                    <div class="flex h-11 w-11 items-center justify-center rounded-xl bg-linear-to-br from-emerald-500 to-emerald-700 text-white shadow-sm">
                        <flux:icon.document-text class="size-6" />
                    </div>
                    <div>
                        <div class="flex items-center gap-2">
                            <flux:heading size="lg">{{ __('Detail SPR') }}</flux:heading>
                            <span @class([
                                'inline-flex rounded-full px-2 py-0.5 text-[10px] font-bold uppercase tracking-wider',
                                $badgeCls,
                            ])>{{ $badgeLabel }}</span>
                        </div>
                        <flux:subheading class="font-mono">{{ $spr->nomor_display }}</flux:subheading>
                    </div>
                </div>
            </div>

            <div class="flex items-center gap-2">
                @if (auth()->user()?->can('spr.akad') && in_array($spr->status, ['approved', 'akad'], true))
                    {{-- Sementara di sini; pindah ke Rencana Akad begitu modulnya dipakai --}}
                    <flux:button size="sm" icon="check-badge"
                                 :variant="$spr->tgl_akad ? 'filled' : 'primary'"
                                 wire:click="openTandaiAkad">
                        {{ $spr->tgl_akad ? __('Akad '.$spr->tgl_akad->format('d/m/Y')) : __('Tandai Sudah Akad') }}
                    </flux:button>
                @endif

                <a href="{{ route('marketing.spr.list') }}" wire:navigate
                   class="inline-flex items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3 py-1.5 text-xs font-semibold text-zinc-700 transition hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-200 dark:hover:bg-zinc-800">
                    <flux:icon.magnifying-glass class="size-3.5" />
                    {{ __('Cari SPR Lain') }}
                </a>
            </div>
        </div>

        {{-- BANNER SWITCHING (Pindah Kavling) --}}
        @php $switching = $spr->switching(); @endphp
        @if ($switching)
            @if ($switching->spr_lama_a_id === $spr->id || $switching->spr_lama_b_id === $spr->id)
                @php
                    $sprBaru = $switching->spr_lama_a_id === $spr->id ? $switching->sprBaruA : $switching->sprBaruB;
                @endphp
                <div class="mb-4 rounded-lg border border-orange-200 bg-orange-50 p-3 dark:border-orange-900 dark:bg-orange-950/30">
                    <div class="flex items-start gap-2">
                        <flux:icon.arrows-right-left class="mt-0.5 size-4 shrink-0 text-orange-600" />
                        <div class="flex-1 text-xs text-orange-800 dark:text-orange-200">
                            <div class="font-bold">{{ __('SPR ini sudah dipindah (Pindah Kavling)') }}</div>
                            <div class="mt-0.5">
                                Nomor referensi: <span class="font-mono font-bold">{{ $switching->nomor_switching }}</span>
                                · Diproses {{ $switching->processed_at?->translatedFormat('d M Y H:i') }}
                                · Oleh {{ $switching->processedBy?->name ?? '—' }}
                            </div>
                            <div class="mt-1">
                                {{ __('SPR baru:') }}
                                <a href="{{ route('marketing.spr.show', $sprBaru->id) }}" wire:navigate class="font-mono font-bold underline">
                                    {{ $sprBaru?->nomor_display }} (unit {{ $sprBaru?->rumah?->kode_unit }})
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            @elseif ($switching->spr_baru_a_id === $spr->id || $switching->spr_baru_b_id === $spr->id)
                @php
                    $sprLama = $switching->spr_baru_a_id === $spr->id ? $switching->sprLamaA : $switching->sprLamaB;
                @endphp
                <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 p-3 dark:border-emerald-900 dark:bg-emerald-950/30">
                    <div class="flex items-start gap-2">
                        <flux:icon.sparkles class="mt-0.5 size-4 shrink-0 text-emerald-600" />
                        <div class="flex-1 text-xs text-emerald-800 dark:text-emerald-200">
                            <div class="font-bold">{{ __('SPR ini hasil Pindah Kavling') }}</div>
                            <div class="mt-0.5">
                                Nomor referensi: <span class="font-mono font-bold">{{ $switching->nomor_switching }}</span>
                                · Diproses {{ $switching->processed_at?->translatedFormat('d M Y H:i') }}
                            </div>
                            <div class="mt-1">
                                {{ __('Berasal dari SPR lama:') }}
                                <a href="{{ route('marketing.spr.show', $sprLama->id) }}" wire:navigate class="font-mono font-bold underline">
                                    {{ $sprLama?->nomor_display }} (unit {{ $sprLama?->rumah?->kode_unit }})
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            @endif
        @endif

        {{-- TABS --}}
        <div class="mb-4 flex items-center gap-1 border-b border-zinc-200 dark:border-zinc-700">
            <button type="button" wire:click="setTab('spr')"
                    @class([
                        'flex items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-bold transition -mb-px',
                        'border-emerald-600 text-emerald-700 dark:border-emerald-400 dark:text-emerald-400' => $activeTab === 'spr',
                        'border-transparent text-zinc-500 hover:text-zinc-700 dark:hover:text-zinc-200' => $activeTab !== 'spr',
                    ])>
                <flux:icon.document class="size-4" />
                {{ __('SPR') }}
            </button>
            <button type="button" wire:click="setTab('rincian')"
                    @class([
                        'flex items-center gap-2 border-b-2 px-4 py-2.5 text-sm font-bold transition -mb-px',
                        'border-emerald-600 text-emerald-700 dark:border-emerald-400 dark:text-emerald-400' => $activeTab === 'rincian',
                        'border-transparent text-zinc-500 hover:text-zinc-700 dark:hover:text-zinc-200' => $activeTab !== 'rincian',
                    ])>
                <flux:icon.calculator class="size-4" />
                {{ __('Rincian Harga') }}
            </button>
        </div>

        {{-- ============ TAB: SPR PREVIEW ============ --}}
        @if ($activeTab === 'spr')
            @include('pages::marketing._spr-document')

            {{-- ============ LEGACY PREVIEW (dinonaktifkan, dipindah ke partial) ============ --}}
            @if (false)
            <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900">

                {{-- Document title --}}
                <div class="border-b border-zinc-200 px-6 py-5 text-center dark:border-zinc-700">
                    <h2 class="text-base font-extrabold uppercase tracking-wide text-zinc-900 underline decoration-2 underline-offset-4 dark:text-white">
                        {{ __('Surat Pemesanan dan Konfirmasi Pembelian Rumah') }}
                    </h2>
                </div>

                {{-- Date + No SPR --}}
                <div class="grid grid-cols-1 gap-3 border-b border-zinc-200 bg-zinc-50/50 px-6 py-3 text-xs dark:border-zinc-700 dark:bg-zinc-800/30 md:grid-cols-2">
                    <div>
                        <span class="text-zinc-500">{{ __('Tanggal') }} :</span>
                        <span class="ms-2 font-bold text-zinc-900 dark:text-white">{{ $spr->tanggal_spr?->format('d/m/Y') }}</span>
                    </div>
                    <div class="md:text-right">
                        <span class="text-zinc-500">{{ __('Nomor SPR') }} :</span>
                        <span class="ms-2 font-mono font-bold text-zinc-900 dark:text-white">{{ $spr->nomor_display }}</span>
                    </div>
                </div>

                {{-- 2-column: Customer info (left) + Syarat (right) --}}
                <div class="grid grid-cols-1 gap-x-8 gap-y-5 px-6 py-5 md:grid-cols-2">

                    {{-- LEFT: Identitas pemesan --}}
                    <div>
                        <h3 class="mb-3 text-sm font-bold text-zinc-900 dark:text-white">{{ __('Yang bertanda tangan dibawah ini') }}</h3>
                        <table class="w-full text-xs">
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                <tr>
                                    <td class="w-6 py-2 align-top text-zinc-500">1.</td>
                                    <td class="w-28 py-2 align-top text-zinc-600 dark:text-zinc-400">{{ __('Nama') }}</td>
                                    <td class="w-3 py-2 align-top text-zinc-400">:</td>
                                    <td class="py-2 font-semibold text-zinc-900 dark:text-white">{{ $prospect?->nama_lengkap }}</td>
                                </tr>
                                <tr>
                                    <td class="py-2 align-top text-zinc-500">2.</td>
                                    <td class="py-2 align-top text-zinc-600 dark:text-zinc-400">{{ __('No KTP') }}</td>
                                    <td class="py-2 align-top text-zinc-400">:</td>
                                    <td class="py-2 font-mono font-semibold text-zinc-900 dark:text-white">{{ $prospect?->nik ?? '—' }}</td>
                                </tr>
                                <tr>
                                    <td class="py-2 align-top text-zinc-500">3.</td>
                                    <td class="py-2 align-top text-zinc-600 dark:text-zinc-400">{{ __('Alamat') }}</td>
                                    <td class="py-2 align-top text-zinc-400">:</td>
                                    <td class="py-2 text-zinc-900 dark:text-white">{{ $alamatProspect ?: '—' }}</td>
                                </tr>
                                <tr>
                                    <td class="py-2 align-top text-zinc-500">4.</td>
                                    <td class="py-2 align-top text-zinc-600 dark:text-zinc-400">{{ __('Nama Kantor') }}</td>
                                    <td class="py-2 align-top text-zinc-400">:</td>
                                    <td class="py-2 text-zinc-900 dark:text-white">
                                        @if ($prospect?->tempatKerja?->nama)
                                            <span class="font-semibold">{{ $prospect->tempatKerja->nama }}</span>
                                            @if ($alamatKantor)
                                                <div class="mt-0.5 text-zinc-600 dark:text-zinc-400">{{ $alamatKantor }}</div>
                                            @endif
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td class="py-2 align-top text-zinc-500">5.</td>
                                    <td class="py-2 align-top text-zinc-600 dark:text-zinc-400">{{ __('No Telp') }}</td>
                                    <td class="py-2 align-top text-zinc-400">:</td>
                                    <td class="py-2 text-zinc-900 dark:text-white">
                                        <div class="grid grid-cols-[80px_1fr] gap-y-1">
                                            <span class="text-zinc-500">{{ __('HP') }}</span>
                                            <span class="font-mono font-semibold">{{ $prospect?->hp ?? '—' }}</span>
                                            <span class="text-zinc-500">{{ __('Kantor') }}</span>
                                            <span class="font-mono">{{ $prospect?->hp_2 ?? '—' }}</span>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <div class="mt-3 text-[11px] italic text-zinc-600 dark:text-zinc-400">
                            {{ __('Dengan ini memesan untuk membeli sebidang tanah diatasnya di perumahan') }}
                            <strong class="not-italic text-zinc-900 dark:text-white">{{ $proyek?->nama_proyek ?? '—' }}</strong>
                            {{ __('dengan syarat dan ketentuan:') }}
                        </div>

                        {{-- Info unit (I. Detail Unit) --}}
                        <div class="mt-4">
                            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700">
                                <h3 class="border-b border-zinc-200 bg-zinc-50 px-3 py-1.5 text-xs font-bold text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-white">
                                    {{ __('I. Unit & Harga') }}
                                </h3>
                                {{-- Unit info --}}
                                <div class="grid grid-cols-3 gap-2 border-b border-zinc-200 px-3 py-2 text-xs dark:border-zinc-700">
                                    <div><span class="text-zinc-500">Blok/No</span> <span class="ms-1 font-mono font-bold">{{ $rumah?->blok }}/{{ $rumah?->nomor_unit }}</span></div>
                                    <div><span class="text-zinc-500">Type</span> <span class="ms-1 font-bold">{{ $tipe?->nama_tipe ?? '—' }}</span></div>
                                    <div><span class="text-zinc-500">LT/LB</span> <span class="ms-1 font-mono">{{ (int) ($rumah?->luas_tanah ?? 0) }}/{{ (int) ($rumah?->luas_bangunan ?? 0) }}</span></div>
                                </div>

                                {{-- Harga breakdown --}}
                                @php
                                    $kategoriLabel = $spr->kategori === 'subsidi' ? 'Subsidi' : 'Komersil';
                                @endphp
                                <table class="w-full text-xs">
                                    <thead class="bg-zinc-100 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400">
                                        <tr>
                                            <th class="px-3 py-1.5 text-left font-semibold"></th>
                                            <th class="px-3 py-1.5 text-right font-semibold">{{ $kategoriLabel }}</th>
                                            <th class="w-10 px-2 py-1.5 text-center font-semibold"></th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        <tr>
                                            <td class="px-3 py-1.5 text-zinc-600">Harga JUAL/AJB</td>
                                            <td class="px-3 py-1.5 text-right font-mono tabular-nums font-semibold">Rp {{ $fmt($spr->harga_jual) }}</td>
                                            <td class="px-2 py-1.5 text-center text-zinc-400"></td>
                                        </tr>
                                        <tr>
                                            <td class="px-3 py-1.5 text-zinc-600">PPN</td>
                                            @if ((float) $spr->ppn > 0)
                                                <td class="px-3 py-1.5 text-right font-mono tabular-nums font-semibold text-amber-600">Rp {{ $fmt($spr->ppn) }}</td>
                                            @else
                                                <td class="px-3 py-1.5 text-right font-mono tabular-nums text-zinc-400">Rp 0</td>
                                            @endif
                                            <td class="px-2 py-1.5 text-center text-zinc-500">+</td>
                                        </tr>
                                        @if ((float) $spr->biaya_tambahan > 0)
                                            <tr>
                                                <td class="px-3 py-1.5 text-zinc-600">Biaya Administrasi</td>
                                                <td class="px-3 py-1.5 text-right font-mono tabular-nums font-semibold">Rp {{ $fmt($spr->biaya_tambahan) }}</td>
                                                <td class="px-2 py-1.5 text-center text-zinc-500">+/+</td>
                                            </tr>
                                        @endif
                                        @if ((float) $spr->diskon > 0)
                                            <tr>
                                                <td class="px-3 py-1.5 text-zinc-600">Diskon</td>
                                                <td class="px-3 py-1.5 text-right font-mono tabular-nums text-rose-600">(Rp {{ $fmt($spr->diskon) }})</td>
                                                <td class="px-2 py-1.5 text-center text-zinc-500">−</td>
                                            </tr>
                                        @endif
                                        <tr class="bg-zinc-50 dark:bg-zinc-800/50">
                                            <td class="px-3 py-1.5 font-bold">Harga Jual All In</td>
                                            <td class="px-3 py-1.5 text-right font-mono tabular-nums font-bold">Rp {{ $fmt($spr->total_harga) }}</td>
                                            <td class="px-2 py-1.5 text-center text-zinc-500">+</td>
                                        </tr>
                                        <tr>
                                            <td class="px-3 py-1.5 text-zinc-600">KPR</td>
                                            <td class="px-3 py-1.5 text-right font-mono tabular-nums">Rp {{ $fmt($spr->nilai_kpr) }}</td>
                                            <td class="px-2 py-1.5 text-center text-zinc-500">−/−</td>
                                        </tr>
                                        <tr class="bg-zinc-50 dark:bg-zinc-800/50">
                                            <td class="px-3 py-1.5 font-bold">Total UM</td>
                                            <td class="px-3 py-1.5 text-right font-mono tabular-nums font-bold">Rp {{ $fmt($spr->dp_nominal) }}</td>
                                            <td class="px-2 py-1.5"></td>
                                        </tr>
                                        @if ((float) $spr->sbum > 0)
                                            <tr>
                                                <td class="px-3 py-1.5 text-zinc-600">SBUM</td>
                                                <td class="px-3 py-1.5 text-right font-mono tabular-nums">Rp {{ $fmt($spr->sbum) }}</td>
                                                <td class="px-2 py-1.5"></td>
                                            </tr>
                                        @endif
                                        <tr class="bg-orange-50 dark:bg-orange-950/30">
                                            <td class="px-3 py-1.5 font-bold text-orange-900 dark:text-orange-300">UM Sendiri</td>
                                            <td class="px-3 py-1.5 text-right font-mono tabular-nums font-extrabold text-orange-700 dark:text-orange-300">Rp {{ $fmt($spr->um_net) }}</td>
                                            <td class="px-2 py-1.5"></td>
                                        </tr>
                                        <tr class="bg-emerald-50 dark:bg-emerald-950/30">
                                            <td class="px-3 py-1.5 font-bold text-emerald-900 dark:text-emerald-300">UTJ</td>
                                            <td class="px-3 py-1.5 text-right font-mono tabular-nums font-bold text-emerald-700 dark:text-emerald-300">Rp {{ $fmt($spr->utj_nominal) }}</td>
                                            <td class="px-2 py-1.5 text-center text-[10px] text-emerald-700 dark:text-emerald-400">
                                                Tgl<br><span class="font-bold">{{ $spr->utj_tanggal_transaksi?->format('d/m/y') ?? '—' }}</span>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            {{-- Jadwal/Termin Pembayaran --}}
                            <div class="mt-3 overflow-hidden rounded-lg border border-zinc-200 dark:border-zinc-700">
                                <h3 class="border-b border-zinc-200 bg-zinc-50 px-3 py-1.5 text-xs font-bold text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-white">
                                    {{ __('II. Jadwal / Termin Pembayaran') }}
                                </h3>
                                <table class="w-full text-xs">
                                    <thead class="bg-zinc-50 text-zinc-600 dark:bg-zinc-800/30 dark:text-zinc-400">
                                        <tr>
                                            <th class="w-12 px-2 py-1.5 text-center font-semibold">Ke</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Uang Muka</th>
                                            <th class="px-2 py-1.5 text-left font-semibold">Tanggal</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        @php
                                            $umTermins = $termins->where('jenis', 'um')->sortBy('urutan')->values();
                                        @endphp
                                        @for ($i = 1; $i <= 5; $i++)
                                            @php $t = $umTermins->firstWhere('urutan', $i); @endphp
                                            <tr>
                                                <td class="px-2 py-1.5 text-center font-mono font-bold">ke {{ $i }}</td>
                                                <td class="px-2 py-1.5 font-mono">
                                                    @if ($t)
                                                        Rp {{ $fmt($t->jumlah_jadwal) }}
                                                    @else
                                                        <span class="text-zinc-300">Rp.</span>
                                                    @endif
                                                </td>
                                                <td class="px-2 py-1.5">
                                                    @if ($t?->tanggal_jadwal)
                                                        {{ $t->tanggal_jadwal->format('d-M-y') }}
                                                    @else
                                                        <span class="text-zinc-300">Tgl :</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endfor
                                    </tbody>
                                </table>
                            </div>

                            {{-- III. Harga Jual All In Sudah Termasuk Biaya Administrasi --}}
                            <div class="mt-4 rounded-lg border border-zinc-200 dark:border-zinc-700">
                                <h3 class="border-b border-zinc-200 bg-zinc-50 px-3 py-1.5 text-xs font-bold text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-white">
                                    {{ __('III. Harga Jual All In Sudah Termasuk Biaya Administrasi') }} :
                                </h3>
                                <div class="space-y-1.5 px-3 py-2 text-[11px]">
                                    <div class="flex gap-2">
                                        <span class="w-16 shrink-0 text-zinc-500">- Notaris</span>
                                        <span class="text-zinc-700 dark:text-zinc-300">: Biaya AJB, Validasi BPHTB, BN</span>
                                    </div>
                                    <div class="flex gap-2">
                                        <span class="w-16 shrink-0 text-zinc-500">- Umum</span>
                                        <span class="text-zinc-700 dark:text-zinc-300">: Biaya Splitzing Sertifikat, Biaya Utilities, Biaya KPR</span>
                                    </div>
                                    <div class="flex gap-2">
                                        <span class="w-16 shrink-0 text-zinc-500">- Pajak</span>
                                        <span class="text-zinc-700 dark:text-zinc-300">: BPHTB, PBB, IMB, PPN dan Biaya-biaya resmi sesuai ketentuan pemerintah</span>
                                    </div>
                                </div>
                            </div>

                            {{-- IV. Harga Belum Termasuk Biaya --}}
                            <div class="mt-3 rounded-lg border border-zinc-200 dark:border-zinc-700">
                                <h3 class="border-b border-zinc-200 bg-zinc-50 px-3 py-1.5 text-xs font-bold text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-white">
                                    {{ __('IV. Harga Belum Termasuk Biaya') }} :
                                </h3>
                                <div class="space-y-1.5 px-3 py-2 text-[11px]">
                                    <div class="flex items-baseline gap-2">
                                        <span class="whitespace-nowrap text-zinc-500">- Materai</span>
                                        <span class="flex-1 border-b border-dotted border-zinc-300 dark:border-zinc-600"></span>
                                        <span class="whitespace-nowrap font-mono text-zinc-700 dark:text-zinc-300">: Rp.</span>
                                    </div>
                                    <div class="flex items-baseline gap-2">
                                        <span class="whitespace-nowrap text-zinc-500">- Saldo mengendap ( persyaratan Bank )</span>
                                        <span class="flex-1 border-b border-dotted border-zinc-300 dark:border-zinc-600"></span>
                                        <span class="whitespace-nowrap font-mono text-zinc-700 dark:text-zinc-300">: Rp.</span>
                                    </div>
                                    <div class="flex items-baseline gap-2">
                                        <span class="whitespace-nowrap text-zinc-500">- Harga Kelebihan Tanah (jika ada)</span>
                                        <span class="flex-1 border-b border-dotted border-zinc-300 dark:border-zinc-600"></span>
                                        <span class="whitespace-nowrap font-mono text-zinc-700 dark:text-zinc-300">: Rp.</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- RIGHT: Syarat & Kondisi --}}
                    <div>
                        <div class="rounded-lg border border-zinc-200 dark:border-zinc-700">
                            <h3 class="border-b border-zinc-200 bg-zinc-50 px-3 py-1.5 text-xs font-bold text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800/50 dark:text-white">
                                {{ __('V. Syarat dan Kondisi') }}
                            </h3>
                            <div class="px-4 py-3">
                                @php $vaListSyarat = $spr->rumah?->virtualAccount ?? collect(); @endphp
                                <ol class="space-y-2 text-[11px] leading-relaxed text-zinc-700 dark:text-zinc-300" style="list-style-type: decimal; padding-left: 18px;">
                                    <li>{{ __('Pihak pembeli wajib membayar uang tanda jadi (UTJ) dan uang muka sesuai ketentuan pada poin I SPKP (disepakati) selambat-lambatnya dalam waktu 15 (lima belas) hari kalender sejak SPKP ini di tandatangani pembeli. Apabila pembayaran uang muka ke-1 pada SPKP tidak dilakukan dalam waktu 15 (lima belas) hari kalender, maka pembeli dianggap membatalkan secara sepihak dan uang tanda jadi yang telah di bayarkan tidak dapat dikembalikan (hangus).') }}</li>
                                    <li>{{ __('Pembeli wajib menyiapkan dan menyerahkan kelengkapan berkas pembelian dalam waktu 15 (lima belas) hari kalender sejak pembayaran uang tanda jadi, apabila dalam kurun waktu tersebut pembeli belum menyerahkan berkas kepada Developer maka pembeli dianggap membatalkan pembelian secara sepihak.') }}</li>
                                    <li>{{ __('Apabila pihak pembeli dengan alasan apapun juga telah lalai atau tidak dapat melunasi/memenuhi pembayaran uang muka sesuai waktu/tanggal yang telah di tetapkan dan disepakati sesuai JADWAL TERMIN PEMBAYARAN (Poin II SPKP) serta tidak menyerahkan data-data/berkas KPR sesuai jadwal waktu pada ayat (2) diatas sehingga mengakibatkan pembatalan pembelian unit rumah, maka uang tanda jadi yang telah dibayarkan tidak dapat dikembalikan (hangus) dan seluruh uang muka yang telah dibayarkan dapat dikembalikan setelah dipotong biaya administrasi sebesar Rp. 2.000.000,- (dua juta rupiah).') }}</li>
                                    <li>{{ __('Apabila terjadi keterlambatan pembayaran uang muka dari jadwal yang telah ditentukan, akan dikenakan denda/bunga sebesar 3% (tiga persen) per bulan (1% per hari), dan jika keterlambatan tersebut berlangsung selama 2 (dua) bulan berturut-turut sejak pembayaran uang muka ke-2, maka Pihak Pembeli dianggap membatalkan secara sepihak (sesuai ayat 3).') }}</li>
                                    <li>{{ __('Pindah kaviling atau ganti nama setelah uang tanda jadi masuk dikenakan biaya tambahan sebesar Rp. 1.000.000,-/unit.') }}</li>
                                    <li>{!! __('Apabila terjadi pembatalan KPR oleh Bank (unit <strong>Subsidi dan Komersil</strong>), maka uang muka dikembalikan 100% dan untuk uang tanda jadi yang telah dibayarkan tidak dapat dikembalikan (hangus) sesuai ayat 1.') !!}</li>
                                    <li>{{ __('Dalam hal terdapat perbedaan luas tanah, antara luas tanah yang tertulis di SPKP dengan luas hasil pengukuran instansi berwenang (BPN) atau luas yang tercantum dalam buku sertifikat sampai batas toleransi 3% (tiga persen), maka kedua belah pihak setuju dan sepakat tidak akan melakukan penuntutan apapun juga serta menerima luas berdasarkan buku Sertifikat tanah yang terbit.') }}</li>
                                    <li>
                                        {{ __('Pembayaran :') }}
                                        <div class="mt-1 space-y-0.5 pl-3">
                                            <div>
                                                a. {!! __('Semua Pembayaran harus dilakukan di kasir atau transfer ke Virtual Account A/n <strong>PT. LANGIT MEMBANGUN INDONESIA</strong> :') !!}
                                                @if ($vaListSyarat->isNotEmpty())
                                                    <div class="mt-0.5 space-y-0.5 pl-3">
                                                        @foreach ($vaListSyarat as $va)
                                                            <div>{{ $va->bank?->nama ?? 'Bank' }} VA : <strong class="font-mono">{{ $va->nomor_va }}</strong></div>
                                                        @endforeach
                                                    </div>
                                                @endif
                                            </div>
                                            <div>b. {{ __('Bukti Transfer/bukti setor Bank harap diberikan kepada kasir Developer.') }}</div>
                                            <div>c. {{ __('Kwitansi resmi dapat diperoleh di kasir Perusahaan dengan membawa bukti transfer Bank/bukti setor Bank untuk ditukarkan.') }}</div>
                                            <div>d. {{ __('Pembayaran dianggap sah apabila sudah dilakukan validasi oleh kasir Developer.') }}</div>
                                        </div>
                                    </li>
                                    <li>{{ __('Developer tidak bertanggung jawab atas semua pembayaran yang di lakukan pembeli diluar ketentuan pada poin 8 diatas.') }}</li>
                                </ol>

                                <div class="mt-4 text-[11px] italic text-zinc-600 dark:text-zinc-400">
                                    {{ __('Demikian Surat Pesanan dan Konfirmasi Pembayaran ini dibuat, dan telah disetujui oleh pemesan untuk dapat digunakan sebagaimana mestinya.') }}
                                </div>

                                {{-- Pemesan (customer) — materai + nama, di bawah paragraf "Demikian", right-aligned --}}
                                <div class="mt-4 flex justify-end">
                                    <div class="flex flex-col items-center gap-2">
                                        <div class="text-[11px] font-bold uppercase tracking-wider text-zinc-700 dark:text-zinc-200">
                                            {{ __('Pemesan') }}
                                        </div>
                                        <div class="flex h-16 w-14 items-center justify-center rounded border-2 border-dashed border-zinc-300 text-center text-[9px] italic leading-tight text-zinc-400 dark:border-zinc-600">
                                            Materai<br>Tempel
                                        </div>
                                        <div class="mt-4 border-t border-zinc-400 px-8 pt-1 text-xs font-bold text-zinc-900 dark:border-zinc-500 dark:text-white">
                                            ( {{ $prospect?->nama_lengkap ?? '—' }} )
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ============ TANDA TANGAN OTORISASI (Sales / Keuangan / PM) ============ --}}
                @php
                    // Pilih TTD yang file-nya benar-benar ada: snapshot SPR dulu,
                    // fallback ke TTD terdaftar milik sales/user kalau snapshot
                    // null atau filenya sudah terhapus (sales gambar ulang TTD).
                    $pickTtd = function (?string ...$kandidat): ?string {
                        foreach ($kandidat as $p) {
                            if ($p && is_file(storage_path('app/public/'.$p))) {
                                return $p;
                            }
                        }

                        return null;
                    };

                    $ttdBoxes = [
                        [
                            'role'      => 'Sales',
                            'name'      => $spr->sales?->nama,
                            'path'      => $pickTtd($spr->ttd_sales_path, $spr->sales?->tanda_tangan_path),
                            'color'     => 'orange',
                            'stampAt'   => $spr->created_at,
                        ],
                        [
                            'role'      => 'Keuangan',
                            'name'      => $spr->utjConfirmedBy?->name,
                            'path'      => $pickTtd($spr->ttd_finance_path, $spr->utjConfirmedBy?->tanda_tangan_path),
                            'color'     => 'emerald',
                            'stampAt'   => $spr->utj_confirmed_at,
                        ],
                        [
                            'role'      => 'Project Manager',
                            'name'      => $spr->pmApprovedBy?->name,
                            'path'      => $pickTtd($spr->ttd_pm_path, $spr->pmApprovedBy?->tanda_tangan_path),
                            'color'     => 'violet',
                            'stampAt'   => $spr->pm_approved_at,
                        ],
                    ];
                    $ttdColor = [
                        'orange'  => 'bg-orange-50 border-orange-200 text-orange-700 dark:bg-orange-950/20 dark:border-orange-900/50 dark:text-orange-300',
                        'emerald' => 'bg-emerald-50 border-emerald-200 text-emerald-700 dark:bg-emerald-950/20 dark:border-emerald-900/50 dark:text-emerald-300',
                        'violet'  => 'bg-violet-50 border-violet-200 text-violet-700 dark:bg-violet-950/20 dark:border-violet-900/50 dark:text-violet-300',
                    ];
                @endphp
                <div class="mx-6 mt-4 grid grid-cols-1 gap-3 sm:grid-cols-3">
                    @foreach ($ttdBoxes as $ttd)
                        <div class="overflow-hidden rounded-lg border {{ $ttdColor[$ttd['color']] }}">
                            <div class="border-b border-current/20 px-3 py-1.5 text-center text-[10px] font-bold uppercase tracking-wider">
                                {{ __($ttd['role']) }}
                            </div>
                            <div class="flex h-24 items-center justify-center bg-white p-2 dark:bg-zinc-900">
                                @if ($ttd['path'] && is_file(storage_path('app/public/'.$ttd['path'])))
                                    <img src="{{ Illuminate\Support\Facades\Storage::disk('public')->url($ttd['path']) }}"
                                         alt="ttd-{{ $ttd['role'] }}"
                                         class="max-h-full max-w-full object-contain">
                                @else
                                    <div class="flex flex-col items-center gap-1 text-center">
                                        <flux:icon.pencil-square class="size-5 text-zinc-300 dark:text-zinc-700" />
                                        <span class="text-[9px] italic text-zinc-400">{{ __('belum ditandatangani') }}</span>
                                    </div>
                                @endif
                            </div>
                            <div class="border-t border-current/20 bg-white px-3 py-1.5 text-center dark:bg-zinc-900">
                                <div class="text-[11px] font-bold text-zinc-900 dark:text-white">
                                    ( {{ $ttd['name'] ?? '—' }} )
                                </div>
                                @if ($ttd['stampAt'])
                                    <div class="text-[9px] text-zinc-500">
                                        {{ $ttd['stampAt']->translatedFormat('d M Y · H:i') }}
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
            @endif

            {{-- Bottom action bar --}}
            <div class="mt-4 flex flex-col gap-3 rounded-2xl border-2 border-emerald-200 bg-emerald-50/40 px-6 py-4 dark:border-emerald-900/50 dark:bg-emerald-950/20 sm:flex-row sm:items-center sm:justify-between">
                    <div class="text-xs">
                        @if ($spr->utj_confirmed_at)
                            <div class="flex items-center gap-1.5 font-semibold text-emerald-700 dark:text-emerald-400">
                                <flux:icon.check-circle class="size-4" />
                                {{ __('UTJ diterima') }} {{ $spr->utj_tanggal_transaksi?->format('d/m/Y') }}
                            </div>
                        @else
                            <div class="flex items-center gap-1.5 text-amber-700 dark:text-amber-400">
                                <flux:icon.clock class="size-4" />
                                {{ __('Menunggu verifikasi UTJ oleh Keuangan') }}
                            </div>
                        @endif
                    </div>

                @can('spr.cetak')
                <div class="flex flex-wrap items-center gap-2">
                    @if ($spr->materai_stamped_at && $spr->materai_file_path)
                        <a href="{{ route('marketing.spr.materai-pdf', $spr->id) }}" target="_blank" rel="noopener"
                           class="inline-flex items-center gap-1.5 rounded-lg border border-purple-500 bg-white px-3 py-1.5 text-sm font-semibold text-purple-700 shadow-sm transition hover:bg-purple-50">
                            <flux:icon.document-check class="size-4" />
                            {{ __('Cetak SPR Final') }}
                        </a>
                    @endif

                    @if ($spr->status === 'approved' && $spr->pm_approved_at)
                        <a href="{{ route('marketing.spr.print', $spr->id) }}" target="_blank" rel="noopener"
                           class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white shadow-sm transition hover:bg-emerald-700">
                            <flux:icon.printer class="size-4" />
                            {{ __('Cetak SPR Konsumen') }}
                        </a>
                    @elseif ($spr->status === 'approved' && ! $spr->pm_approved_at)
                        <flux:button variant="ghost" icon="printer" disabled>
                            {{ __('Menunggu Approval Project Manager') }}
                        </flux:button>
                    @else
                        <flux:button variant="ghost" icon="printer" disabled>
                            {{ __('Cetak (hanya untuk SPR Disetujui)') }}
                        </flux:button>
                    @endif
                </div>
                @endcan
            </div>

            {{-- Card "Dokumen SPR TTD + Meterai" dihilangkan — flow baru pakai TTD digital konsumen + e-Materai Peruri lewat menu terpisah --}}
        @endif

        {{-- ============ TAB: RINCIAN HARGA ============ --}}
        @if ($activeTab === 'rincian')

            {{-- Top info card --}}
            <div class="mb-4 rounded-2xl border border-zinc-200 bg-white p-5 shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                <div class="mb-3 flex items-center gap-3 border-b border-zinc-200 pb-3 dark:border-zinc-700">
                    <span class="font-mono text-sm font-bold text-zinc-900 dark:text-white">{{ __('SPR') }} : {{ $spr->nomor_display }}</span>
                    @if ($proyek?->nama_perumahan)
                        <span class="text-xs text-zinc-500">·</span>
                        <span class="text-xs font-semibold text-zinc-700 dark:text-zinc-300">{{ $proyek->nama_perumahan }}</span>
                    @endif
                </div>
                <dl class="grid grid-cols-1 gap-x-6 gap-y-2 text-xs sm:grid-cols-2 lg:grid-cols-3">
                    <div class="flex justify-between gap-2"><dt class="text-zinc-500">Blok</dt><dd class="font-mono font-semibold">{{ $rumah?->kode_unit }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-zinc-500">Pelunasan</dt><dd class="font-semibold uppercase">{{ Spr::JENIS_PEMBAYARAN[$spr->jenis_pembayaran] ?? $spr->jenis_pembayaran }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-zinc-500">Type</dt><dd class="font-semibold">{{ $tipe?->nama_tipe ?? '—' }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-zinc-500">Sales</dt><dd class="font-semibold">{{ $sales?->nama ?? '—' }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-zinc-500">Nama</dt><dd class="font-semibold">{{ $prospect?->nama_lengkap }}</dd></div>
                    <div class="flex justify-between gap-2"><dt class="text-zinc-500">HP</dt><dd class="font-mono font-semibold">{{ $prospect?->hp }}</dd></div>
                </dl>

                {{-- Timeline Proses — tahap internal SPR (data aktual) + tahap eksternal KPR (placeholder modul mendatang) --}}
                @php
                    $timelineInternal = [
                        [
                            'label' => 'SPR Terbit',
                            'value' => $spr->tanggal_spr?->format('d/m/Y'),
                            'done' => (bool) $spr->tanggal_spr,
                        ],
                        [
                            'label' => 'UTJ Ditransaksi',
                            'value' => $spr->utj_tanggal_transaksi?->format('d/m/Y'),
                            'done' => (bool) $spr->utj_tanggal_transaksi,
                        ],
                        [
                            'label' => 'UTJ Diverifikasi',
                            'value' => $spr->utj_confirmed_at?->format('d/m/Y'),
                            'done' => (bool) $spr->utj_confirmed_at,
                        ],
                        [
                            'label' => 'Disetujui PM',
                            'value' => $spr->pm_approved_at?->format('d/m/Y'),
                            'done' => (bool) $spr->pm_approved_at,
                        ],
                        [
                            'label' => 'TTD Konsumen',
                            'value' => $spr->konsumen_signed_at?->format('d/m/Y'),
                            'done' => (bool) $spr->konsumen_signed_at,
                        ],
                        [
                            'label' => 'e-Materai',
                            'value' => $spr->materai_stamped_at?->format('d/m/Y'),
                            'done' => (bool) $spr->materai_stamped_at,
                        ],
                        [
                            'label' => 'SPR Final',
                            'value' => $spr->spr_finalized_at?->format('d/m/Y'),
                            'done' => (bool) $spr->spr_finalized_at,
                        ],
                    ];
                    $p = $spr->pemberkasan; // \App\Models\Master\SprPemberkasan|null
                    $timelineEksternal = [
                        [
                            'label' => 'Berkas KPR',
                            'value' => $p?->bm_tanggal?->format('d/m/Y'),
                            'done' => (bool) $p?->bm_tanggal,
                        ],
                        [
                            'label' => 'Wawancara',
                            'value' => $p?->wcr_tanggal?->format('d/m/Y'),
                            'done' => (bool) $p?->wcr_tanggal,
                        ],
                        [
                            'label' => 'SP3K',
                            'value' => $p?->sp3k_tanggal?->format('d/m/Y'),
                            'done' => (bool) $p?->sp3k_tanggal,
                        ],
                        [
                            'label' => 'Rencana Akad',
                            'value' => $p?->rencana_akad_tanggal?->format('d/m/Y'),
                            'done' => (bool) $p?->rencana_akad_tanggal,
                        ],
                        [
                            'label' => 'Akad AJB',
                            'value' => $spr->tgl_akad?->format('d/m/Y'),
                            'done' => (bool) $spr->tgl_akad,
                        ],
                    ];

                    $renderItem = function ($t) {
                        $done = $t['done'] ?? false;
                        return [$done, $t['label'], $t['value'] ?? null];
                    };
                @endphp

                <div class="mt-4 space-y-3">
                    {{-- Tahap Internal SPR --}}
                    <div class="rounded-lg border border-zinc-200 bg-zinc-50/60 p-3 dark:border-zinc-700 dark:bg-zinc-800/30">
                        <div class="mb-2 flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-zinc-500">
                            <flux:icon.clock class="size-3" />
                            {{ __('Tahapan Penjualan') }}
                        </div>
                        <div class="grid grid-cols-2 gap-x-6 gap-y-1.5 text-xs sm:grid-cols-4 lg:grid-cols-7">
                            @foreach ($timelineInternal as $t)
                                <div class="flex flex-col">
                                    <dt class="flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wider text-zinc-500">
                                        @if ($t['done'] ?? false)
                                            <flux:icon.check-circle class="size-3 text-emerald-600" />
                                        @else
                                            <flux:icon.minus-circle class="size-3 text-zinc-300" />
                                        @endif
                                        {{ $t['label'] }}
                                    </dt>
                                    <dd class="mt-0.5 font-semibold {{ ($t['done'] ?? false) ? 'text-zinc-900 dark:text-white' : 'text-zinc-400' }}">
                                        @if ($t['value'])
                                            {{ $t['value'] }}
                                        @else
                                            <span class="italic text-[10px]">Belum</span>
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- Tahap Pemberkasan KPR (sinkron dari modul Pemberkasan) --}}
                    <div class="rounded-lg border border-zinc-200 bg-zinc-50/60 p-3 dark:border-zinc-700 dark:bg-zinc-800/30">
                        <div class="mb-2 flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-zinc-500">
                            <flux:icon.clock class="size-3" />
                            {{ __('Tahapan Pemberkasan') }}
                        </div>
                        <div class="grid grid-cols-2 gap-x-6 gap-y-1.5 text-xs sm:grid-cols-3 lg:grid-cols-5">
                            @foreach ($timelineEksternal as $t)
                                <div class="flex flex-col">
                                    <dt class="flex items-center gap-1 text-[10px] font-semibold uppercase tracking-wider text-zinc-500">
                                        @if ($t['done'] ?? false)
                                            <flux:icon.check-circle class="size-3 text-emerald-600" />
                                        @else
                                            <flux:icon.minus-circle class="size-3 text-zinc-300" />
                                        @endif
                                        {{ $t['label'] }}
                                    </dt>
                                    <dd class="mt-0.5 font-semibold {{ ($t['done'] ?? false) ? 'text-zinc-900 dark:text-white' : 'text-zinc-400' }}">
                                        @if ($t['value'])
                                            {{ $t['value'] }}
                                        @else
                                            <span class="italic text-[10px]">Belum</span>
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>

            {{-- 3-column: Harga Konsumen | Rencana | Realisasi --}}
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">

                {{-- ===== HARGA KONSUMEN ===== --}}
                <div class="rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
                        <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Harga Konsumen') }}</h3>
                    </div>
                    <div class="space-y-1 px-4 py-3 text-xs">
                        <div class="flex justify-between"><dt class="text-zinc-500">Harga Pricelist</dt><dd class="font-mono tabular-nums">{{ $fmt($spr->harga_jual) }}</dd></div>
                        @if ((float) $spr->diskon > 0)
                            <div class="flex justify-between"><dt class="text-zinc-500">Diskon</dt><dd class="font-mono tabular-nums text-rose-600">({{ $fmt($spr->diskon) }})</dd></div>
                        @endif
                        @if ((float) $spr->biaya_tambahan > 0)
                            <div class="flex justify-between"><dt class="text-zinc-500">Biaya Tambahan</dt><dd class="font-mono tabular-nums">{{ $fmt($spr->biaya_tambahan) }}</dd></div>
                        @endif
                        <div class="flex justify-between border-t border-zinc-200 pt-1.5 dark:border-zinc-700">
                            <dt class="font-semibold">DPP (Harga Net)</dt>
                            <dd class="font-mono font-bold tabular-nums">{{ $fmt((float) $spr->harga_jual - (float) $spr->diskon + (float) $spr->biaya_tambahan) }}</dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-zinc-500">PPN</dt>
                            @if ((float) $spr->ppn > 0)
                                <dd class="font-mono tabular-nums text-amber-600">{{ $fmt($spr->ppn) }}</dd>
                            @else
                                <dd class="font-mono tabular-nums text-zinc-400">0</dd>
                            @endif
                        </div>
                        <div class="flex justify-between rounded-md bg-emerald-50 px-2 py-1.5 dark:bg-emerald-950/30">
                            <dt class="font-bold text-emerald-900 dark:text-emerald-300">Total Harga</dt>
                            <dd class="font-mono font-extrabold tabular-nums text-emerald-700 dark:text-emerald-300">{{ $fmt($spr->total_harga) }}</dd>
                        </div>

                        @if ((float) $spr->sbum > 0)
                            <div class="mt-3 border-t border-dashed border-zinc-300 pt-2 dark:border-zinc-700">
                                <div class="mb-1 text-[10px] font-bold uppercase tracking-wider text-zinc-500">{{ __('Potongan') }}</div>
                                <div class="flex justify-between"><dt class="text-zinc-500">SBUM</dt><dd class="font-mono tabular-nums">{{ $fmt($spr->sbum) }}</dd></div>
                                <div class="flex justify-between border-t border-zinc-200 pt-1 dark:border-zinc-700">
                                    <dt class="font-semibold">Total Potongan</dt>
                                    <dd class="font-mono font-bold tabular-nums">{{ $fmt($spr->sbum) }}</dd>
                                </div>
                            </div>
                        @endif

                        <div class="mt-3 space-y-1 border-t border-dashed border-zinc-300 pt-2 dark:border-zinc-700">
                            <div class="flex justify-between"><dt class="text-zinc-500">Nilai KPR Bank</dt><dd class="font-mono tabular-nums">{{ $fmt($spr->nilai_kpr) }}</dd></div>
                            {{-- Komersial: UM langsung ke bank, tidak dicatat di sistem developer --}}
                            @if ($spr->kategori !== 'komersial')
                                <div class="flex justify-between"><dt class="text-zinc-500">Uang Muka (UM)</dt><dd class="font-mono tabular-nums">{{ $fmt($spr->dp_nominal) }}</dd></div>
                                <div class="flex justify-between rounded-md bg-orange-50 px-2 py-1.5 dark:bg-orange-950/30">
                                    <dt class="font-bold text-orange-900 dark:text-orange-300">UM yang harus dibayar</dt>
                                    <dd class="font-mono font-extrabold tabular-nums text-orange-700 dark:text-orange-300">{{ $fmt($spr->um_net) }}</dd>
                                </div>

                                {{-- PROMO PENJUALAN — ditanggung developer; angka SPR di atas tetap.
                                     Satu SPR bisa membawa lebih dari satu promo (mis. booking fee + diskon UM). --}}
                                @if ($spr->promo_penjualan_id)
                                    <div class="mt-2 rounded-md border border-fuchsia-200 bg-fuchsia-50 px-2 py-1.5 dark:border-fuchsia-900/50 dark:bg-fuchsia-950/30">
                                        @forelse ($spr->daftarPromo as $dp)
                                            <div @class(['flex items-center justify-between gap-2', 'mt-1 border-t border-fuchsia-200 pt-1 dark:border-fuchsia-900' => ! $loop->first])>
                                                <span class="flex min-w-0 items-center gap-1 font-bold text-fuchsia-800 dark:text-fuchsia-200">
                                                    <flux:icon.ticket class="size-3.5 shrink-0" /> <span class="truncate" title="{{ $dp->promoPenjualan?->nama }}">{{ $dp->promoPenjualan?->nama }}</span>
                                                </span>
                                                <span class="flex shrink-0 items-center gap-2">
                                                    <span class="font-mono tabular-nums text-fuchsia-700 dark:text-fuchsia-300">− {{ $fmt($dp->totalPotongan()) }}</span>
                                                    @can('promo.kelola')
                                                        <button type="button" class="text-[10px] text-fuchsia-700 underline dark:text-fuchsia-300"
                                                                wire:click="bukaLepasPromo({{ $dp->promo_penjualan_id }})">{{ __('Lepas') }}</button>
                                                    @endcan
                                                </span>
                                            </div>
                                            {{-- Semua promo disajikan sebagai potongan uang muka; yang
                                                 membedakan hanya dari mana potongannya diambil. --}}
                                            <p class="text-[10px] text-fuchsia-700 dark:text-fuchsia-300">
                                                {{ (float) $dp->potongan_utj > 0 ? 'Diambil dari booking fee.' : 'Diambil dari cicilan UM terakhir.' }}
                                                @if ($dp->alasan)
                                                    · {{ __('Susulan:') }} {{ $dp->alasan }}
                                                @endif
                                            </p>
                                            @if ($dp->promoPenjualan?->bersyarat() && $dp->syarat_terpenuhi)
                                                <p class="text-[10px] text-violet-700 dark:text-violet-300">{{ __('Konsumen dinyatakan memenuhi syarat:') }} {{ $dp->promoPenjualan->syarat }}</p>
                                            @endif
                                        @empty
                                            <div class="flex items-center gap-1 font-bold text-fuchsia-800 dark:text-fuchsia-200">
                                                <flux:icon.ticket class="size-3.5" /> {{ $spr->promoPenjualan?->nama }}
                                            </div>
                                        @endforelse
                                        <div class="mt-1 flex justify-between border-t border-fuchsia-200 pt-1 dark:border-fuchsia-900"><dt class="text-fuchsia-700 dark:text-fuchsia-300">Potongan uang muka (developer)</dt><dd class="font-mono tabular-nums">− {{ $fmt($spr->totalPromo()) }}</dd></div>
                                        <div class="flex justify-between font-bold"><dt>UM dibayar konsumen</dt><dd class="font-mono tabular-nums">{{ $fmt($spr->umKonsumen()) }}</dd></div>
                                        <div class="flex justify-between text-fuchsia-700 dark:text-fuchsia-300">
                                            <dt>Transfer booking fee <span class="text-[10px]">(UTJ {{ $fmt($spr->utj_nominal) }})</span></dt>
                                            <dd class="font-mono tabular-nums">{{ $fmt($spr->utjKonsumen()) }}</dd>
                                        </div>
                                    </div>
                                @elseif ($spr->promo_syarat_terpenuhi === false && $this->daftarPromo->isNotEmpty())
                                    <p class="mt-2 text-[11px] text-zinc-500">{{ __('Sales menyatakan konsumen tidak memenuhi syarat promo saat SPR dibuat.') }}</p>
                                @endif
                                @if ($this->daftarPromo->isNotEmpty())
                                    <button type="button" wire:click="bukaPromo"
                                            class="mt-2 flex w-full items-center justify-center gap-1 rounded-md border border-dashed border-fuchsia-300 px-2 py-1.5 text-fuchsia-700 hover:bg-fuchsia-50 dark:border-fuchsia-800 dark:text-fuchsia-300 dark:hover:bg-fuchsia-950/30">
                                        <flux:icon.ticket class="size-3.5" />
                                        {{ $spr->promo_penjualan_id ? __('Tambah promo lain') : __('Lampirkan promo yang terlewat') }}
                                    </button>
                                @endif
                            @endif
                        </div>
                    </div>
                </div>

                {{-- ===== RENCANA PEMBAYARAN ===== --}}
                @php
                    $bf = $termins->firstWhere('jenis', 'bf');
                    $ums = $termins->where('jenis', 'um')->sortBy('urutan');
                    // um_net = total UM kewajiban customer (sudah termasuk UTJ 500rb di dalamnya).
                    $utjNominal = (float) $spr->utj_nominal;
                    $totalUm = $spr->umKonsumen();
                    $rencanaUangMasuk = $totalUm + (float) $spr->nilai_kpr + (float) $spr->sbum;
                @endphp
                <div class="rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
                        <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Rencana Pembayaran') }}</h3>
                    </div>
                    <div class="space-y-3 px-4 py-3 text-xs">

                        {{-- UTJ + Uang Muka --}}
                        <div>
                            <div class="mb-1 flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-orange-700 dark:text-orange-400">
                                <flux:icon.banknotes class="size-3" />
                                {{ $spr->kategori === 'komersial' ? __('UTJ') : __('Uang Muka') }}
                            </div>

                            {{-- UTJ row: cek berdasarkan realisasi jenis 'bf'. Patokannya UTJ yang
                                 wajib dibayar konsumen — dengan promo booking fee lebih kecil dari jadwal di SPR. --}}
                            @if ($bf)
                                @php
                                    $bfDibayar = (float) $spr->realisasiPembayaran->where('jenis', 'bf')->sum('jumlah');
                                    $bfWajib = (float) $spr->promo_potongan_utj > 0
                                        ? min((float) $bf->jumlah_jadwal, $spr->utjKonsumen())
                                        : (float) $bf->jumlah_jadwal;
                                    $bfCair = $bfDibayar >= $bfWajib;
                                @endphp
                                <div class="flex items-center justify-between gap-2 border-b border-zinc-100 py-1 dark:border-zinc-800">
                                    <span class="w-14 font-mono text-zinc-600">UTJ</span>
                                    <span class="flex-1 text-zinc-500">{{ $bf->tanggal_jadwal?->format('d/m/Y') ?? '—' }}</span>
                                    <div class="flex flex-col items-end">
                                        <span class="font-mono tabular-nums">{{ $fmt($bfWajib) }}</span>
                                        @if ($bfWajib < (float) $bf->jumlah_jadwal)
                                            <span class="font-mono text-[9px] text-fuchsia-600 dark:text-fuchsia-400">UTJ {{ $fmt($bf->jumlah_jadwal) }} · promo</span>
                                        @endif
                                    </div>
                                    @if ($bfCair)
                                        <flux:icon.check-circle class="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" title="Sudah cair" />
                                    @else
                                        <flux:icon.clock class="size-3.5 shrink-0 text-amber-500" title="Belum cair" />
                                    @endif
                                </div>
                            @endif

                            {{-- UM cicilan — hanya subsidi (komersial: langsung ke bank) --}}
                            @if ($spr->kategori !== 'komersial')
                                @php
                                    $totalUmRealisasi = (float) $spr->realisasiPembayaran->where('jenis', 'um')->sum('jumlah');
                                    $sisaAlokasi = $totalUmRealisasi;
                                @endphp
                                @foreach ($ums as $t)
                                    @php
                                        $terminJumlah = (float) $t->jumlah_jadwal;
                                        if ($sisaAlokasi >= $terminJumlah) {
                                            $status = 'lunas';
                                            $terbayar = $terminJumlah;
                                            $sisaAlokasi -= $terminJumlah;
                                        } elseif ($sisaAlokasi > 0) {
                                            $status = 'partial';
                                            $terbayar = $sisaAlokasi;
                                            $sisaAlokasi = 0;
                                        } else {
                                            $status = 'belum';
                                            $terbayar = 0;
                                        }
                                    @endphp
                                    <div class="flex items-center justify-between gap-2 border-b border-zinc-100 py-1 dark:border-zinc-800">
                                        <span class="w-14 font-mono text-zinc-600">UM-{{ $t->urutan }}</span>
                                        <span class="flex-1 text-zinc-500">{{ $t->tanggal_jadwal?->format('d/m/Y') ?? '—' }}</span>
                                        <div class="flex flex-col items-end">
                                            <span class="font-mono tabular-nums">{{ $fmt($terminJumlah) }}</span>
                                            @if ($status === 'partial')
                                                <span class="font-mono text-[9px] text-amber-600">Terbayar {{ $fmt($terbayar) }}</span>
                                            @endif
                                        </div>
                                        @if ($status === 'lunas')
                                            <flux:icon.check-circle class="size-3.5 shrink-0 text-emerald-600 dark:text-emerald-400" title="Lunas" />
                                        @elseif ($status === 'partial')
                                            <flux:icon.clock class="size-3.5 shrink-0 text-amber-500" title="Partial: Rp {{ number_format($terbayar, 0, ',', '.') }}" />
                                        @else
                                            <flux:icon.minus-circle class="size-3.5 shrink-0 text-zinc-300 dark:text-zinc-600" title="Belum" />
                                        @endif
                                    </div>
                                @endforeach
                                <div class="flex justify-between rounded-md bg-emerald-50 px-2 py-1.5 dark:bg-emerald-950/30">
                                    <dt class="font-bold text-emerald-900 dark:text-emerald-200">Total UM</dt>
                                    <dd class="font-mono font-bold tabular-nums text-emerald-700 dark:text-emerald-300">{{ $fmt($totalUm) }}</dd>
                                </div>
                                @if ($kurangUm > 0)
                                    <div class="mt-1 flex justify-between rounded-md bg-amber-50 px-2 py-1 text-[11px] dark:bg-amber-950/30">
                                        <dt class="font-semibold text-amber-800 dark:text-amber-300">Sisa Kurang</dt>
                                        <dd class="font-mono font-bold tabular-nums text-amber-700 dark:text-amber-300">{{ $fmt($kurangUm) }}</dd>
                                    </div>
                                @elseif ($lebihUm > 0)
                                    <div class="mt-1 flex justify-between rounded-md bg-amber-50 px-2 py-1 text-[11px] dark:bg-amber-950/30">
                                        <dt class="font-semibold text-amber-800 dark:text-amber-300">Kelebihan Bayar</dt>
                                        <dd class="font-mono font-bold tabular-nums text-amber-700 dark:text-amber-300">{{ $fmt($lebihUm) }}</dd>
                                    </div>
                                @endif
                            @endif
                        </div>

                        {{-- SBUM (Subsidi Bantuan Uang Muka) — dari bank, terpisah dari plafon KPR --}}
                        @if ((float) $spr->sbum > 0)
                            <div class="border-t border-dashed border-zinc-300 pt-3 dark:border-zinc-700">
                                <div class="mb-1 flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-purple-700 dark:text-purple-400">
                                    <flux:icon.gift class="size-3" />
                                    {{ __('SBUM (Subsidi Bantuan Uang Muka)') }}
                                </div>
                                <div class="flex items-center justify-between gap-2 rounded-md bg-purple-50/50 px-2 py-1.5 dark:bg-purple-950/20">
                                    <span class="flex-1 text-zinc-600">Nominal</span>
                                    <span class="font-mono font-bold tabular-nums text-purple-700 dark:text-purple-300">{{ $fmt($spr->sbum) }}</span>
                                    <flux:icon.clock class="size-3.5 shrink-0 text-amber-500" title="Menunggu cair" />
                                </div>
                            </div>
                        @endif

                        {{-- KPR --}}
                        @if ($spr->jenis_pembayaran === 'kpr')
                            <div class="border-t border-dashed border-zinc-300 pt-3 dark:border-zinc-700">
                                <div class="mb-1 flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-blue-700 dark:text-blue-400">
                                    <flux:icon.building-library class="size-3" />
                                    {{ __('KPR') }}
                                </div>
                                <div class="flex items-center justify-between gap-2 border-b border-zinc-100 py-1 dark:border-zinc-800">
                                    <span class="flex-1 text-zinc-600">Plafon</span>
                                    <span class="font-mono tabular-nums">{{ $fmt($spr->nilai_kpr) }}</span>
                                    <flux:icon.clock class="size-3.5 shrink-0 text-amber-500" title="Belum cair (modul SP3K belum ada)" />
                                </div>
                                <div class="flex justify-between rounded-md bg-zinc-100 px-2 py-1.5 dark:bg-zinc-800/50">
                                    <dt class="font-bold">Total KPR</dt>
                                    <dd class="font-mono font-bold tabular-nums">{{ $fmt((float) $spr->nilai_kpr) }}</dd>
                                </div>
                                <div class="mt-1 flex justify-between rounded-md bg-amber-50 px-2 py-1 text-[11px] dark:bg-amber-950/30">
                                    <dt class="font-semibold text-amber-800 dark:text-amber-300">Kurang</dt>
                                    <dd class="font-mono font-bold tabular-nums text-amber-700 dark:text-amber-300">{{ $fmt((float) $spr->nilai_kpr) }}</dd>
                                </div>
                            </div>
                        @endif

                        {{-- Rencana uang masuk --}}
                        <div class="rounded-md bg-emerald-50 px-2 py-1.5 dark:bg-emerald-950/30">
                            <div class="flex justify-between">
                                <dt class="font-bold text-emerald-900 dark:text-emerald-300">Rencana Uang Masuk</dt>
                                <dd class="font-mono font-extrabold tabular-nums text-emerald-700 dark:text-emerald-300">
                                    {{ $fmt($rencanaUangMasuk) }}
                                </dd>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- ===== REALISASI PEMBAYARAN ===== --}}
                @php
                    $canAddTrx = auth()->user()?->can('pembayaran.kelola') && in_array($spr->status, ['approved', 'submitted']);
                    // Komersial: UM cicilan langsung ke bank (bukan ke developer) → tidak boleh input realisasi UM
                    $canAddUmTrx = $canAddTrx && $spr->kategori !== 'komersial';
                @endphp
                <div class="rounded-2xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="flex items-center justify-between gap-2 border-b border-zinc-200 px-4 py-2.5 dark:border-zinc-700">
                        <div class="flex items-center gap-2">
                            <h3 class="text-sm font-bold text-zinc-900 dark:text-white">{{ __('Realisasi Pembayaran') }}</h3>
                            @if ($spr->switched_to_spr_id)
                                <span class="inline-flex items-center gap-1 rounded-full bg-orange-100 px-2 py-0.5 text-[9px] font-bold uppercase tracking-wider text-orange-700 dark:bg-orange-950/50 dark:text-orange-300">
                                    <flux:icon.archive-box class="size-2.5" />
                                    {{ __('Riwayat · sudah dipindah') }}
                                </span>
                            @endif
                        </div>
                        @if ($canAddUmTrx)
                            <flux:button size="sm" variant="primary" icon="plus" wire:click="openTambahTransaksi">
                                {{ __('Tambah Transaksi') }}
                            </flux:button>
                        @endif
                    </div>
                    <div class="space-y-4 px-4 py-3 text-xs">

                        {{-- ============ UTJ (Booking Fee) ============ --}}
                        @php
                            $realisasiUtj = $spr->realisasiPembayaran->where('jenis', 'bf');
                        @endphp
                        <div>
                            <div class="mb-1 flex items-center justify-between gap-1.5">
                                <div class="flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-purple-700 dark:text-purple-400">
                                    <flux:icon.ticket class="size-3" />
                                    {{ __('UTJ (Booking Fee)') }}
                                </div>
                                @if ($realisasiUtj->isNotEmpty())
                                    <span class="inline-flex items-center gap-1 rounded-full bg-emerald-100 px-2 py-0.5 text-[9px] font-bold uppercase tracking-wider text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300">
                                        <flux:icon.check class="size-2.5" />
                                        {{ __('Lunas') }}
                                    </span>
                                @else
                                    <span class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[9px] font-bold uppercase tracking-wider text-amber-700 dark:bg-amber-950/50 dark:text-amber-300">
                                        <flux:icon.clock class="size-2.5" />
                                        {{ __('Menunggu') }}
                                    </span>
                                @endif
                            </div>
                            @if ($realisasiUtj->isNotEmpty())
                                @foreach ($realisasiUtj as $r)
                                    <div class="flex items-center justify-between gap-2 rounded-md bg-purple-50/50 px-2 py-1.5 text-[11px] dark:bg-purple-950/20">
                                        <div class="flex items-center gap-2">
                                            @if ($r->nomor_kwitansi)
                                                <a href="{{ route('marketing.spr.kuitansi', ['id' => $spr->id, 'realisasiId' => $r->id]) }}"
                                                   target="_blank" rel="noopener"
                                                   class="font-mono text-purple-700 underline-offset-2 hover:underline dark:text-purple-300"
                                                   title="Buka kuitansi">
                                                    {{ $r->nomor_kwitansi }}
                                                </a>
                                            @else
                                                <span class="font-mono text-zinc-400">—</span>
                                            @endif
                                            <span class="text-zinc-500">·</span>
                                            <span class="text-zinc-500">{{ $r->tanggal_bayar?->format('d/m/Y') }}</span>@if ($r->bank)<span class="text-zinc-400"> · {{ \App\Support\BankPengirim::singkat($r->bank->nama) }}</span>@endif
                                        </div>
                                        <span class="font-mono font-bold tabular-nums text-purple-700 dark:text-purple-300">{{ $fmt($r->jumlah) }}</span>
                                    </div>
                                @endforeach
                            @else
                                <div class="rounded-md bg-zinc-50 px-2 py-3 text-center italic text-[11px] text-zinc-400 dark:bg-zinc-800/30">
                                    {{ __('UTJ belum diverifikasi Keuangan.') }}
                                </div>
                            @endif
                        </div>

                        {{-- ============ UANG MUKA (cicilan) — hanya subsidi ============ --}}
                        @if ($spr->kategori !== 'komersial')
                        <div class="border-t border-dashed border-zinc-200 pt-3 dark:border-zinc-700">
                            <div class="mb-1 flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-orange-700 dark:text-orange-400">
                                <flux:icon.banknotes class="size-3" />
                                {{ __('Uang Muka (Cicilan)') }}
                            </div>
                            <table class="w-full text-[11px]">
                                <thead class="border-b border-zinc-200 text-zinc-500 dark:border-zinc-700">
                                    <tr>
                                        <th class="py-1 text-left font-semibold">Kuitansi</th>
                                        <th class="py-1 text-left font-semibold">Tanggal</th>
                                        <th class="py-1 text-right font-semibold">Masuk</th>
                                        @can('pembayaran.kelola')
                                            @if (! $spr->switched_to_spr_id && $spr->status !== 'cancelled')
                                                <th class="py-1 text-right font-semibold w-8"></th>
                                            @endif
                                        @endcan
                                    </tr>
                                </thead>
                                <tbody>
                                    @php
                                        $realisasiUm = $spr->realisasiPembayaran->where('jenis', 'um');
                                        $canEditRealisasi = auth()->user()?->can('pembayaran.kelola')
                                            && ! $spr->switched_to_spr_id
                                            && $spr->status !== 'cancelled';
                                    @endphp
                                    @forelse ($realisasiUm as $r)
                                        <tr class="border-b border-zinc-100 dark:border-zinc-800">
                                            <td class="py-1 font-mono">
                                                @if ($r->nomor_kwitansi)
                                                    <a href="{{ route('marketing.spr.kuitansi', ['id' => $spr->id, 'realisasiId' => $r->id]) }}"
                                                       target="_blank" rel="noopener"
                                                       class="text-emerald-700 underline-offset-2 hover:underline dark:text-emerald-400"
                                                       title="Buka kuitansi di tab baru">
                                                        {{ $r->nomor_kwitansi }}
                                                    </a>
                                                @else
                                                    <span class="text-zinc-400">—</span>
                                                @endif
                                            </td>
                                            <td class="py-1">{{ $r->tanggal_bayar?->format('d/m/Y') }}@if ($r->bank)<span class="text-zinc-400"> · {{ \App\Support\BankPengirim::singkat($r->bank->nama) }}</span>@endif</td>
                                            <td class="py-1 text-right font-mono tabular-nums">{{ $fmt($r->jumlah) }}</td>
                                            @if ($canEditRealisasi)
                                                <td class="py-1 text-right">
                                                    <button type="button" wire:click="openEditRealisasi({{ $r->id }})"
                                                            class="rounded p-1 text-zinc-400 transition hover:bg-amber-50 hover:text-amber-700 dark:hover:bg-amber-950/30"
                                                            title="{{ __('Edit realisasi (koreksi nominal / tanggal)') }}">
                                                        <flux:icon.pencil-square class="size-3.5" />
                                                    </button>
                                                    <button type="button" wire:click="openHapusRealisasi({{ $r->id }})"
                                                            class="rounded p-1 text-zinc-400 transition hover:bg-rose-50 hover:text-rose-700 dark:hover:bg-rose-950/30"
                                                            title="{{ __('Hapus realisasi (salah input)') }}">
                                                        <flux:icon.trash class="size-3.5" />
                                                    </button>
                                                </td>
                                            @endif
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="{{ $canEditRealisasi ? 4 : 3 }}" class="py-3 text-center italic text-zinc-400">{{ __('Belum ada UM cair.') }}</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                            <div class="mt-1 flex items-center justify-between rounded-md bg-zinc-100 px-2 py-1.5 dark:bg-zinc-800/50">
                                <dt class="font-bold">Total UM Cair</dt>
                                <dd class="font-mono font-bold tabular-nums">{{ $fmt($totalUmDibayar) }}</dd>
                            </div>

                            {{-- Rincian supaya jelas dasar hitungnya: UTJ ikut mengurangi kewajiban UM --}}
                            <div class="mt-1 space-y-0.5 rounded-md bg-zinc-50 px-2 py-1.5 text-[11px] dark:bg-zinc-800/30">
                                <div class="flex justify-between text-zinc-600 dark:text-zinc-400">
                                    <dt>UTJ (booking fee)</dt>
                                    <dd class="font-mono tabular-nums">{{ $fmt($utjDibayar) }}</dd>
                                </div>
                                <div class="flex justify-between border-t border-zinc-200 pt-0.5 font-semibold text-zinc-700 dark:border-zinc-700 dark:text-zinc-300">
                                    <dt>Total masuk</dt>
                                    <dd class="font-mono tabular-nums">{{ $fmt($totalDibayar) }}</dd>
                                </div>
                                @if ($spr->totalPromo() > 0)
                                    <div class="flex justify-between text-zinc-500">
                                        <dt>UM di SPR</dt>
                                        <dd class="font-mono tabular-nums">{{ $fmt($spr->um_net) }}</dd>
                                    </div>
                                    <div class="flex justify-between text-fuchsia-700 dark:text-fuchsia-300">
                                        <dt>Potongan promo (developer)</dt>
                                        <dd class="font-mono tabular-nums">− {{ $fmt($spr->totalPromo()) }}</dd>
                                    </div>
                                @endif
                                <div class="flex justify-between text-zinc-500">
                                    <dt>Kewajiban UM</dt>
                                    <dd class="font-mono tabular-nums">{{ $fmt($spr->umKonsumen()) }}</dd>
                                </div>
                            </div>

                            @if ($kurangUm > 0)
                                <div class="mt-1 flex items-center justify-between rounded-md bg-rose-50 px-2 py-1.5 dark:bg-rose-950/30">
                                    <dt class="font-bold text-rose-700 dark:text-rose-400">Sisa UM</dt>
                                    <dd class="font-mono font-bold tabular-nums text-rose-700 dark:text-rose-400">{{ $fmt($kurangUm) }}</dd>
                                </div>
                            @elseif ($lebihUm > 0)
                                {{-- Kelebihan bayar = hak refund konsumen. Tidak boleh cuma ditulis "Lunas". --}}
                                <div class="mt-1 flex items-center justify-between rounded-md bg-amber-50 px-2 py-1.5 dark:bg-amber-950/30">
                                    <dt class="font-bold text-amber-800 dark:text-amber-300">{{ __('Kelebihan Bayar') }}</dt>
                                    <dd class="font-mono font-bold tabular-nums text-amber-800 dark:text-amber-300">{{ $fmt($lebihUm) }}</dd>
                                </div>
                            @else
                                <div class="mt-1 flex items-center justify-between rounded-md bg-emerald-50 px-2 py-1.5 dark:bg-emerald-950/30">
                                    <dt class="font-bold text-emerald-700 dark:text-emerald-400">{{ __('UM Lunas') }}</dt>
                                    <dd>
                                        <flux:icon.check-circle class="size-4 text-emerald-700 dark:text-emerald-400" />
                                    </dd>
                                </div>
                            @endif
                        </div>
                        @endif {{-- end kategori !== komersial (UM cicilan section) --}}

                        {{-- KPR realisasi - placeholder --}}
                        @if ($spr->jenis_pembayaran === 'kpr')
                            <div class="border-t border-dashed border-zinc-300 pt-3 dark:border-zinc-700">
                                <div class="mb-1 flex items-center gap-1.5 text-[10px] font-bold uppercase tracking-wider text-blue-700 dark:text-blue-400">
                                    <flux:icon.building-library class="size-3" />
                                    {{ __('KPR') }}
                                </div>
                                <div class="rounded-md bg-zinc-50 px-2 py-3 text-center italic text-[11px] text-zinc-400 dark:bg-zinc-800/30">
                                    {{ __('Pencairan KPR akan tercatat setelah modul Akad/SP3K tersedia.') }}
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        {{-- ═══════════════ BIAYA PINALTI (kiri) & BIAYA TAMBAHAN UNIT (kanan) ═══════════════ --}}
        @php
            $btNominal = (float) ($spr->rumah?->biaya_tambahan ?? 0);
            $pinalti = $spr->realisasiPembayaran
                ->whereIn('jenis', array_keys(\App\Models\Master\SprRealisasiPembayaran::JENIS_PINALTI))
                ->sortBy([['tanggal_bayar', 'asc'], ['id', 'asc']]);
            $bolehPinalti = auth()->user()?->can('biayatambahan.kelola')
                && $spr->status !== 'cancelled'
                && ! $spr->switched_to_spr_id;
            $adaPinalti = $activeTab === 'rincian' && ($pinalti->isNotEmpty() || $bolehPinalti);
            $adaBt = $activeTab === 'rincian' && $btNominal > 0;
        @endphp
        @if ($adaPinalti || $adaBt)
            {{-- Berdampingan di layar lebar; di HP bertumpuk, Pinalti di atas. Satu kotak saja tetap selebar penuh. --}}
            <div @class(['mx-auto mt-4 grid max-w-7xl gap-4', 'lg:grid-cols-2' => $adaPinalti && $adaBt])>
                @if ($adaPinalti)
                    <div class="grid min-w-0">
                {{-- min-w-0: tanpa ini tabel di dalamnya melebarkan kotak melewati layar HP,
                     dan tombol Tambah Transaksi serta menu ⋯ (Edit/Hapus) terpotong di kanan. --}}
                <div class="min-w-0 rounded-xl border border-zinc-200 bg-white shadow-sm dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-zinc-200 px-4 py-3 dark:border-zinc-700">
                        <div class="flex items-center gap-2">
                            <flux:icon.receipt-percent class="size-5 text-zinc-500" />
                            <div class="text-sm font-bold">{{ __('Biaya Pinalti') }}</div>
                            @if ($pinalti->isNotEmpty())
                                <span class="font-mono text-xs font-semibold tabular-nums text-zinc-500">Rp {{ $fmt($pinalti->sum('jumlah')) }}</span>
                            @endif
                        </div>
                        @if ($bolehPinalti)
                            <flux:button size="xs" variant="primary" icon="plus" wire:click="openTambahPinalti">
                                {{ __('Tambah Transaksi') }}
                            </flux:button>
                        @endif
                    </div>
                    <div class="px-4 py-3">
                        @if ($pinalti->isEmpty())
                            <p class="text-xs italic text-zinc-400">{{ __('Belum ada biaya ganti nama atau pindah kavling.') }}</p>
                        @else
                            <div class="overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                                <table class="w-full text-xs">
                                    <thead class="bg-zinc-50 dark:bg-zinc-800/50">
                                        <tr class="text-left text-[10px] uppercase text-zinc-500">
                                            <th class="px-3 py-2 font-semibold">{{ __('Tanggal') }}</th>
                                            <th class="px-3 py-2 font-semibold">{{ __('Jenis') }}</th>
                                            <th class="px-3 py-2 font-semibold">{{ __('No Kwitansi') }}</th>
                                            <th class="px-3 py-2 text-right font-semibold">{{ __('Jumlah') }}</th>
                                            <th class="px-3 py-2 font-semibold">{{ __('Keterangan') }}</th>
                                            @if ($bolehPinalti)
                                                {{-- Menempel di kanan: di HP tabelnya digeser, menu Edit/Hapus tetap terlihat. --}}
                                                <th class="sticky right-0 bg-zinc-50 px-3 py-2 dark:bg-zinc-800"></th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                        @foreach ($pinalti as $r)
                                            <tr wire:key="pinalti-{{ $r->id }}" class="hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                                                <td class="whitespace-nowrap px-3 py-1.5">{{ $r->tanggal_bayar?->format('d/m/Y') }}@if ($r->bank)<span class="text-zinc-400"> · {{ \App\Support\BankPengirim::singkat($r->bank->nama) }}</span>@endif</td>
                                                <td class="whitespace-nowrap px-3 py-1.5 font-semibold">{{ \App\Models\Master\SprRealisasiPembayaran::JENIS_PINALTI[$r->jenis] }}</td>
                                                <td class="whitespace-nowrap px-3 py-1.5 font-mono">
                                                    <a href="{{ route('marketing.spr.kuitansi', ['id' => $spr->id, 'realisasiId' => $r->id]) }}"
                                                       target="_blank" rel="noopener"
                                                       class="text-emerald-700 underline-offset-2 hover:underline dark:text-emerald-400"
                                                       title="{{ __('Buka kuitansi di tab baru') }}">{{ $r->nomor_kwitansi }}</a>
                                                </td>
                                                <td class="whitespace-nowrap px-3 py-1.5 text-right font-mono font-semibold tabular-nums">{{ $fmt($r->jumlah) }}</td>
                                                <td class="max-w-xs truncate px-3 py-1.5" title="{{ $r->keterangan }}">{{ $r->keterangan ?: '—' }}</td>
                                                @if ($bolehPinalti)
                                                    <td class="sticky right-0 whitespace-nowrap bg-white px-3 py-1.5 text-right dark:bg-zinc-900">
                                                        <flux:dropdown position="bottom" align="end">
                                                            <flux:button size="xs" icon="ellipsis-horizontal" variant="ghost" />
                                                            <flux:menu>
                                                                <flux:menu.item icon="pencil" wire:click="openEditPinalti({{ $r->id }})">{{ __('Edit') }}</flux:menu.item>
                                                                <flux:menu.separator />
                                                                <flux:menu.item icon="trash" variant="danger" wire:click="openHapusPinalti({{ $r->id }})">{{ __('Hapus') }}</flux:menu.item>
                                                            </flux:menu>
                                                        </flux:dropdown>
                                                    </td>
                                                @endif
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                </div>
                    </div>
                @endif
                @if ($adaBt)
            @php
                $btRealisasi = $spr->rumah->biayaTambahanRealisasi->sortByDesc('tanggal_bayar');
                $btTerbayar = $btRealisasi->where('is_refunded', false)->sum('jumlah');
                $btSisa = max(0, $btNominal - $btTerbayar);
                $btLebih = max(0, $btTerbayar - $btNominal);
                $btAdaRefund = $btRealisasi->where('is_refunded', true)->count() > 0;
                $btProgress = $btNominal > 0 ? min(100, ($btTerbayar / $btNominal) * 100) : 0;
            @endphp

                    <div class="grid min-w-0">
                <div class="min-w-0 rounded-xl border border-amber-200 bg-white shadow-sm dark:border-amber-900/50 dark:bg-zinc-900">
                    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-amber-200 bg-amber-50/50 px-4 py-3 dark:border-amber-900/40 dark:bg-amber-950/20">
                        <div class="flex items-center gap-2">
                            <flux:icon.currency-dollar class="size-5 text-amber-700 dark:text-amber-400" />
                            <div>
                                <div class="text-sm font-bold text-amber-900 dark:text-amber-200">
                                    Biaya Tambahan Unit {{ $rumah?->kode_unit }}
                                </div>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($spr->status !== 'cancelled')
                                {{-- Satu cetakan dua lembar: Surat Pernyataan + SPR Lembar Kedua (jadwal termin). --}}
                                <flux:button size="xs" variant="outline" icon="printer" target="_blank"
                                             :href="route('marketing.spr.biaya-tambahan.cetak', $spr->id)">
                                    Cetak Surat Pernyataan &amp; Lembar Kedua
                                </flux:button>
                            @endif
                            @can('biayatambahan.kelola')
                                @if ($btSisa > 0 && ! ($spr->status === 'cancelled'))
                                    <flux:button size="xs" variant="primary" icon="plus" wire:click="openInputBiayaTambahan">
                                        Input Realisasi
                                    </flux:button>
                                @endif
                                @if ($spr->status === 'cancelled' && $btTerbayar > 0 && ! $btAdaRefund)
                                    <flux:button size="xs" variant="danger" icon="arrow-uturn-left" wire:click="openRefundBiayaTambahan">
                                        Refund Semua
                                    </flux:button>
                                @endif
                            @endcan
                        </div>
                    </div>

                    <div class="px-4 py-3">
                        {{-- Ringkasan --}}
                        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
                            <div>
                                <div class="text-[10px] font-bold uppercase text-zinc-500">Nominal</div>
                                <div class="font-mono text-sm font-bold tabular-nums">Rp {{ $fmt($btNominal) }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] font-bold uppercase text-emerald-600 dark:text-emerald-400">Terbayar</div>
                                <div class="font-mono text-sm font-bold tabular-nums text-emerald-700 dark:text-emerald-400">Rp {{ $fmt($btTerbayar) }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] font-bold uppercase {{ $btSisa > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-zinc-500' }}">Sisa</div>
                                <div class="font-mono text-sm font-bold tabular-nums {{ $btSisa > 0 ? 'text-rose-700 dark:text-rose-400' : '' }}">Rp {{ $fmt($btSisa) }}</div>
                            </div>
                            <div>
                                <div class="text-[10px] font-bold uppercase text-zinc-500">Progress</div>
                                <div class="mt-1 h-2 w-full overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
                                    <div class="h-full rounded-full bg-emerald-500" style="width: {{ $btProgress }}%"></div>
                                </div>
                                <div class="mt-0.5 text-[10px] text-zinc-500">{{ number_format($btProgress, 0) }}% dari target</div>
                            </div>
                        </div>

                        {{-- Table realisasi --}}
                        <div class="mt-3 overflow-x-auto rounded-lg border border-zinc-200 dark:border-zinc-700">
                            <table class="w-full text-xs">
                                <thead class="bg-zinc-50 dark:bg-zinc-800/50">
                                    <tr class="text-left text-[10px] uppercase text-zinc-500">
                                        <th class="px-3 py-2 font-semibold">Tanggal</th>
                                        <th class="px-3 py-2 font-semibold">No Kwitansi</th>
                                        <th class="px-3 py-2 text-right font-semibold">Jumlah</th>
                                        <th class="px-3 py-2 font-semibold">Metode</th>
                                        <th class="px-3 py-2 font-semibold">Keterangan</th>
                                        <th class="px-3 py-2 font-semibold">Input By</th>
                                        <th class="px-3 py-2 text-right font-semibold">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                    @forelse ($btRealisasi as $r)
                                        <tr class="{{ $r->is_refunded ? 'opacity-60 line-through' : '' }} hover:bg-zinc-50 dark:hover:bg-zinc-800/40">
                                            <td class="px-3 py-1.5 whitespace-nowrap">{{ $r->tanggal_bayar->format('d/m/Y') }}</td>
                                            <td class="px-3 py-1.5 whitespace-nowrap font-mono text-[11px]">{{ $r->nomor_kuitansi }}</td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-right font-mono tabular-nums font-semibold">{{ $fmt($r->jumlah) }}</td>
                                            <td class="px-3 py-1.5 whitespace-nowrap">
                                                <flux:badge color="{{ $r->metode === 'cash' ? 'zinc' : 'blue' }}" size="sm">
                                                    {{ $r->labelMetode() }}
                                                </flux:badge>
                                            </td>
                                            <td class="px-3 py-1.5 max-w-xs truncate" title="{{ $r->keterangan }}">
                                                {{ $r->keterangan ?: '—' }}
                                                @if ($r->is_refunded)
                                                    <div class="mt-0.5 text-[10px] italic text-rose-600 dark:text-rose-400 no-underline">
                                                        Refund {{ $r->refunded_at?->format('d/m/Y') }} · {{ $r->refund_keterangan ?: 'SPR dibatalkan' }}
                                                    </div>
                                                @endif
                                            </td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-[10px] text-zinc-500">
                                                {{ $r->inputBy?->name ?? '—' }}
                                            </td>
                                            <td class="px-3 py-1.5 whitespace-nowrap text-right">
                                                @can('biayatambahan.kelola')
                                                    @if (! $r->is_refunded)
                                                        <flux:dropdown position="bottom" align="end">
                                                            <flux:button size="xs" icon="ellipsis-horizontal" variant="ghost" />
                                                            <flux:menu>
                                                                <flux:menu.item icon="pencil" wire:click="openEditBiayaTambahan({{ $r->id }})">Edit</flux:menu.item>
                                                                <flux:menu.separator />
                                                                <flux:menu.item icon="trash" variant="danger" wire:click="openConfirmDeleteBiayaTambahan({{ $r->id }})">Hapus</flux:menu.item>
                                                            </flux:menu>
                                                        </flux:dropdown>
                                                    @endif
                                                @endcan
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="7" class="px-4 py-6 text-center italic text-zinc-400">
                                                Belum ada realisasi biaya tambahan tercatat.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                    </div>
                @endif
            </div>
        @endif

        {{-- ============ MODAL: TAMBAH TRANSAKSI ============ --}}
        {{-- MODAL TANDAI AKAD --}}
        <flux:modal name="tandai-akad" class="md:w-md" focusable>
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Tandai Sudah Akad') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Tanggal akad terisi berarti SPR ini dianggap sudah akad, dan ikut terhitung sebagai realisasi di dashboard serta laporan.') }}
                    </flux:subheading>
                </div>

                <flux:input type="date" wire:model="tglAkadInput" :label="__('Tanggal Akad')" />
                @error('tglAkadInput') <div class="text-xs text-rose-600">{{ $message }}</div> @enderror

                <div class="rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-xs text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-400">
                    {{ __('Untuk sementara ini satu tanggal saja. Pemisahan PPJB dan AJB menyusul kalau Rencana Akad sudah dipakai.') }}
                </div>

                <div class="flex items-center justify-between border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    <div>
                        @if ($spr->tgl_akad)
                            {{-- Untuk membetulkan salah input, bukan membatalkan akadnya --}}
                            <flux:button size="sm" variant="ghost" wire:click="batalkanTandaAkad">
                                {{ __('Batalkan penandaan') }}
                            </flux:button>
                        @endif
                    </div>
                    <div class="flex gap-2">
                        <flux:modal.close><flux:button variant="ghost">{{ __('Batal') }}</flux:button></flux:modal.close>
                        <flux:button variant="primary" wire:click="tandaiAkad">{{ __('Simpan') }}</flux:button>
                    </div>
                </div>
            </div>
        </flux:modal>

        <flux:modal name="tambah-transaksi" class="md:w-lg" focusable>
            <form wire:submit="saveTransaksi" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Tambah Transaksi UM') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Catat pembayaran UM dari customer. Jumlah bebas — bisa cicil sebagian, lunas sekaligus, atau bayar berapa saja.') }}
                    </flux:subheading>
                </div>

                @if ($kurangUm <= 0)
                    {{-- Tetap boleh mencatat meski lunas: kelebihan bayar itu kejadian nyata
                         dan jadi hak refund konsumen. Kalau formnya ditutup, uang yang
                         terlanjur masuk tidak punya tempat dicatat sama sekali. --}}
                    <div class="rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-200">
                        <flux:icon.check-circle class="-mt-0.5 mr-1 inline size-4" />
                        {{ __('UM sudah lunas. Kalau masih ada uang masuk, tetap catat di sini — selisihnya akan tampil sebagai kelebihan bayar.') }}
                    </div>
                @else
                    {{-- Info sisa UM --}}
                    <div class="flex items-center justify-between rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs dark:border-amber-900/50 dark:bg-amber-950/30">
                        <span class="font-semibold text-amber-800 dark:text-amber-200">{{ __('Sisa UM belum dibayar') }}</span>
                        <span class="font-mono font-bold text-amber-900 dark:text-amber-100">Rp {{ number_format($kurangUm, 0, ',', '.') }}</span>
                    </div>
                @endif

                    <div class="grid grid-cols-2 gap-3">
                        <flux:field>
                            <flux:label>{{ __('Tgl Transaksi') }} <span class="ms-1 text-red-500">*</span></flux:label>
                            <flux:input type="date" wire:model="trxTanggal" required />
                            <flux:error name="trxTanggal" />
                        </flux:field>

                        <flux:field>
                            <flux:label>{{ __('Jumlah') }} <span class="ms-1 text-red-500">*</span></flux:label>
                            <x-money-input wire="trxJumlah" required />
                            @if ($kurangUm > 0)
                                <flux:description class="text-[10px]">Sisa: Rp {{ number_format($kurangUm, 0, ',', '.') }}</flux:description>
                            @else
                                <flux:description class="text-[10px] text-amber-600">Melebihi kewajiban — akan tercatat sebagai kelebihan bayar</flux:description>
                            @endif
                            <flux:error name="trxJumlah" />
                        </flux:field>
                    </div>

                    {{-- Preset: Lunas sisa --}}
                    @if ($kurangUm > 0)
                    <button type="button" wire:click="prefillLunas"
                            class="w-full rounded-lg border-2 border-dashed border-emerald-300 bg-emerald-50/50 px-3 py-2 text-xs font-semibold text-emerald-700 transition hover:bg-emerald-100 dark:border-emerald-900/50 dark:bg-emerald-950/20 dark:text-emerald-300">
                        <flux:icon.check-badge class="-mt-0.5 mr-1 inline size-3.5" />
                        {{ __('Preset: Lunas Sisa') }} (Rp {{ number_format($kurangUm, 0, ',', '.') }})
                    </button>
                    @endif

                    <x-metode-bank metode="trxMetode" bank="trxBankId" :nilai="$trxMetode" />

                    <flux:field>
                        <flux:label>{{ __('Keterangan') }} <span class="text-xs font-normal text-zinc-500">— opsional</span></flux:label>
                        <flux:textarea wire:model="trxKeterangan" rows="2" placeholder="Contoh: pelunasan termin 2" />
                        <flux:error name="trxKeterangan" />
                    </flux:field>

                    <div class="rounded-lg bg-zinc-50 px-3 py-2 text-[10px] italic text-zinc-500 dark:bg-zinc-800/50">
                        <flux:icon.information-circle class="-mt-0.5 mr-1 inline size-3" />
                        {{ __('Nomor kuitansi otomatis di-generate 5-digit sequential.') }}
                    </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost" type="button">{{ __('Batal') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" icon="check">
                        {{ __('Simpan') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- ============ MODAL: EDIT REALISASI UM ============ --}}
        <flux:modal name="edit-realisasi" class="md:w-lg" focusable>
            <form wire:submit="saveEditRealisasi" class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ __('Edit Realisasi Pembayaran') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Koreksi tanggal, jumlah, metode, atau keterangan realisasi UM. Nomor kwitansi tetap. Perubahan tercatat di log audit.') }}
                    </flux:subheading>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <flux:field>
                        <flux:label>{{ __('Tanggal Bayar') }} <span class="ms-1 text-red-500">*</span></flux:label>
                        <flux:input type="date" wire:model="editRealisasiTanggal" required />
                        <flux:error name="editRealisasiTanggal" />
                    </flux:field>

                    <flux:field>
                        <flux:label>{{ __('Jumlah (Rp)') }} <span class="ms-1 text-red-500">*</span></flux:label>
                        <x-money-input wire="editRealisasiJumlah" required />
                        <flux:error name="editRealisasiJumlah" />
                    </flux:field>
                </div>

                <x-metode-bank metode="editRealisasiMetode" bank="editRealisasiBankId" :nilai="$editRealisasiMetode"
                               :lama="in_array($editRealisasiMetodeAwal, ['tunai', 'cash'], true) ? $editRealisasiMetodeAwal : null" />

                <flux:field>
                    <flux:label>{{ __('Keterangan') }} <span class="text-xs font-normal text-zinc-500">— opsional</span></flux:label>
                    <flux:textarea wire:model="editRealisasiKeterangan" rows="2" placeholder="Contoh: pelunasan termin 2" />
                    <flux:error name="editRealisasiKeterangan" />
                </flux:field>

                <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[10px] italic text-amber-800 dark:border-amber-900/50 dark:bg-amber-950/20 dark:text-amber-200">
                    <flux:icon.exclamation-triangle class="-mt-0.5 mr-1 inline size-3" />
                    {{ __('Perubahan tercatat di log audit dengan nilai lama & baru. Nomor kwitansi tidak berubah.') }}
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost" type="button">{{ __('Batal') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" icon="check">
                        {{ __('Simpan Perubahan') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- Konfirmasi hapus realisasi UM yang salah input --}}
        <flux:modal name="hapus-realisasi" class="md:w-md" focusable>
            <div class="space-y-4">
                <div class="flex items-start gap-3">
                    <div class="rounded-lg bg-rose-100 p-2 text-rose-700 dark:bg-rose-950/40 dark:text-rose-400">
                        <flux:icon.exclamation-triangle class="size-5" />
                    </div>
                    <div>
                        <flux:heading size="lg">{{ __('Hapus realisasi ini?') }}</flux:heading>
                        <flux:subheading>{{ __('Baris pembayaran akan hilang dari daftar dan sisa UM dihitung ulang.') }}</flux:subheading>
                    </div>
                </div>

                @if ($hapusRealisasiRingkasan)
                    <div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 font-mono text-sm text-rose-900 dark:border-rose-900/40 dark:bg-rose-950/20 dark:text-rose-200">
                        {{ $hapusRealisasiRingkasan }}
                    </div>
                @endif

                <flux:field>
                    <flux:label badge="{{ __('Wajib') }}">{{ __('Alasan penghapusan') }}</flux:label>
                    <flux:input wire:model="hapusRealisasiAlasan"
                                placeholder="{{ __('mis. salah input, dobel dengan kwitansi lain') }}" />
                    <flux:error name="hapusRealisasiAlasan" />
                    <flux:description>
                        {{ __('Alasan dan seluruh isi barisnya dicatat di log aktivitas — setelah dihapus, log itu satu-satunya jejak yang tersisa.') }}
                    </flux:description>
                </flux:field>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Batal') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" icon="trash" wire:click="hapusRealisasi">
                        {{ __('Hapus') }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- ═══════════════════════ MODAL: TAMBAH / EDIT BIAYA PINALTI ═══════════════════════ --}}
        <flux:modal name="biaya-pinalti" class="md:w-lg" focusable>
            <form wire:submit="simpanPinalti" class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ $pinaltiEditId ? __('Edit Biaya Pinalti') : __('Tambah Transaksi Biaya Pinalti') }}</flux:heading>
                    <flux:subheading>{{ __('Kuitansinya memakai nomor urut yang sama dengan kuitansi UM.') }}</flux:subheading>
                </div>

                <flux:field>
                    <flux:label>{{ __('Jenis Biaya') }} <span class="text-rose-500">*</span></flux:label>
                    <div class="grid grid-cols-2 gap-2">
                        @foreach (\App\Models\Master\SprRealisasiPembayaran::JENIS_PINALTI as $kode => $label)
                            <label @class([
                                'flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2 text-sm font-semibold transition',
                                'border-zinc-900 bg-zinc-50 dark:border-white dark:bg-zinc-800' => $pinaltiJenis === $kode,
                                'border-zinc-200 hover:border-zinc-400 dark:border-zinc-700' => $pinaltiJenis !== $kode,
                            ])>
                                <input type="radio" wire:model.live="pinaltiJenis" value="{{ $kode }}">
                                {{ $label }}
                            </label>
                        @endforeach
                    </div>
                    <flux:error name="pinaltiJenis" />
                </flux:field>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Tanggal Bayar') }} <span class="text-rose-500">*</span></flux:label>
                        <flux:input type="date" wire:model="pinaltiTanggal" />
                        <flux:error name="pinaltiTanggal" />
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('Nominal (Rp)') }} <span class="text-rose-500">*</span></flux:label>
                        <x-money-input wire="pinaltiJumlah" placeholder="1.000.000" required />
                        <flux:error name="pinaltiJumlah" />
                    </flux:field>
                </div>

                <x-metode-bank metode="pinaltiMetode" bank="pinaltiBankId" :nilai="$pinaltiMetode"
                               :lama="$pinaltiEditId && in_array($pinaltiMetodeAwal, ['tunai', 'cash'], true) ? $pinaltiMetodeAwal : null" />

                <flux:field>
                    <flux:label>{{ __('Keterangan') }}</flux:label>
                    <flux:textarea wire:model="pinaltiKeterangan" rows="2" placeholder="{{ __('Opsional, mis. pindah dari AC-24 ke DB-18') }}" />
                    <flux:error name="pinaltiKeterangan" />
                </flux:field>

                <div class="flex justify-end gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost" type="button">{{ __('Batal') }}</flux:button></flux:modal.close>
                    <flux:button variant="primary" type="submit" icon="check">
                        {{ $pinaltiEditId ? __('Simpan Perubahan') : __('Simpan') }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="hapus-pinalti" class="md:w-md" focusable>
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Hapus biaya pinalti ini?') }}</flux:heading>
                    <flux:subheading>{{ __('Baris pembayaran beserta kuitansinya hilang dari daftar.') }}</flux:subheading>
                </div>
                @if ($pinaltiHapusRingkasan)
                    <div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 font-mono text-sm text-rose-900 dark:border-rose-900/40 dark:bg-rose-950/20 dark:text-rose-200">
                        {{ $pinaltiHapusRingkasan }}
                    </div>
                @endif
                <flux:field>
                    <flux:label badge="{{ __('Wajib') }}">{{ __('Alasan penghapusan') }}</flux:label>
                    <flux:input wire:model="pinaltiHapusAlasan" placeholder="{{ __('mis. salah input, dobel') }}" />
                    <flux:error name="pinaltiHapusAlasan" />
                </flux:field>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">{{ __('Batal') }}</flux:button></flux:modal.close>
                    <flux:button variant="danger" icon="trash" wire:click="hapusPinalti">{{ __('Hapus') }}</flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- ═══════════════════════ MODAL: INPUT / EDIT BIAYA TAMBAHAN ═══════════════════════ --}}
        <flux:modal name="input-biaya-tambahan" class="md:w-lg" focusable>
            <form wire:submit="saveBiayaTambahan" class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ $btEditId ? __('Edit Realisasi Biaya Tambahan') : __('Input Realisasi Biaya Tambahan') }}</flux:heading>
                    <flux:subheading>
                        Bayar biaya tambahan unit (kavling hook / view / dll). Terpisah dari SPR, tidak memengaruhi cicilan.
                    </flux:subheading>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Tanggal Bayar') }} <span class="text-rose-500">*</span></flux:label>
                        <flux:input type="date" wire:model="btTanggal" />
                        <flux:error name="btTanggal" />
                    </flux:field>
                    <flux:field>
                        <flux:label>{{ __('No Kwitansi') }} <span class="text-rose-500">*</span></flux:label>
                        <flux:input wire:model="btNomorKuitansi" placeholder="mis. KWT-BT/001" />
                        <flux:error name="btNomorKuitansi" />
                    </flux:field>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <flux:field>
                        <flux:label>{{ __('Jumlah (Rp)') }} <span class="text-rose-500">*</span></flux:label>
                        <flux:input wire:model="btJumlah" placeholder="0" />
                        <flux:description>Sisa: Rp {{ number_format((float) ($spr->rumah?->sisa_biaya_tambahan ?? 0), 0, ',', '.') }}</flux:description>
                        <flux:error name="btJumlah" />
                    </flux:field>
                </div>

                <x-metode-bank metode="btMetode" bank="btBankId" :nilai="$btMetode"
                               :lama="$btEditId && in_array($btMetodeAwal, ['tunai', 'cash'], true) ? $btMetodeAwal : null" />

                <flux:field>
                    <flux:label>{{ __('Keterangan') }}</flux:label>
                    <flux:textarea wire:model="btKeterangan" rows="2" placeholder="Opsional (mis. bayar bertahap 1 dari 2)" />
                    <flux:error name="btKeterangan" />
                </flux:field>

                <div class="flex justify-end gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost" type="button">Batal</flux:button></flux:modal.close>
                    <flux:button variant="primary" type="submit" icon="check">
                        {{ $btEditId ? 'Simpan Perubahan' : 'Simpan' }}
                    </flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- ═══════════════════════ MODAL: REFUND SEMUA BIAYA TAMBAHAN (SPR cancelled) ═══════════════════════ --}}
        <flux:modal name="refund-biaya-tambahan" class="md:w-md" focusable>
            <form wire:submit="saveRefundBiayaTambahan" class="space-y-4">
                <div class="flex items-start gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-rose-100 text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
                        <flux:icon.arrow-uturn-left class="size-5" />
                    </div>
                    <div>
                        <flux:heading size="lg">{{ __('Refund Semua Biaya Tambahan') }}</flux:heading>
                        <flux:subheading>SPR sudah dibatalkan — tandai semua realisasi terbayar sebagai refunded.</flux:subheading>
                    </div>
                </div>

                <flux:field>
                    <flux:label>{{ __('Tanggal Refund') }} <span class="text-rose-500">*</span></flux:label>
                    <flux:input type="date" wire:model="btRefundTanggal" />
                    <flux:error name="btRefundTanggal" />
                </flux:field>

                <flux:field>
                    <flux:label>{{ __('Keterangan Refund') }}</flux:label>
                    <flux:textarea wire:model="btRefundKeterangan" rows="2" placeholder="Opsional (mis. via transfer, no ref REF-001)" />
                    <flux:error name="btRefundKeterangan" />
                </flux:field>

                <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[10px] italic text-amber-800 dark:border-amber-900/50 dark:bg-amber-950/20 dark:text-amber-200">
                    <flux:icon.exclamation-triangle class="-mt-0.5 mr-1 inline size-3" />
                    Semua realisasi biaya tambahan (yg belum refunded) akan ditandai refunded. Tidak bisa dibatalkan.
                </div>

                <div class="flex justify-end gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost" type="button">Batal</flux:button></flux:modal.close>
                    <flux:button variant="danger" type="submit" icon="arrow-uturn-left">Refund Semua</flux:button>
                </div>
            </form>
        </flux:modal>

        {{-- ═══════════════════════ MODAL: CONFIRM HAPUS ═══════════════════════ --}}
        <flux:modal name="confirm-delete-biaya-tambahan" class="md:w-md">
            <div class="space-y-4">
                <div class="flex items-start gap-3">
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-rose-100 text-rose-600 dark:bg-rose-950/40 dark:text-rose-400">
                        <flux:icon.trash class="size-5" />
                    </div>
                    <div>
                        <flux:heading size="lg">Hapus Realisasi Biaya Tambahan</flux:heading>
                        <flux:subheading>{{ $btDeleteLabel }}</flux:subheading>
                    </div>
                </div>
                <p class="text-sm text-zinc-600 dark:text-zinc-400">
                    Record ini akan dihapus permanen. Aksi tidak bisa dibatalkan.
                </p>
                <div class="flex justify-end gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-700">
                    <flux:modal.close><flux:button variant="ghost">Batal</flux:button></flux:modal.close>
                    <flux:button variant="danger" wire:click="deleteBiayaTambahan">Hapus</flux:button>
                </div>
            </div>
        </flux:modal>

        {{-- PROMO SUSULAN --}}
        <flux:modal name="promo-susulan" class="md:w-lg">
            <form wire:submit="lampirkanPromo" class="space-y-4">
                <div>
                    <flux:heading size="lg">{{ __('Lampirkan promo yang terlewat') }}</flux:heading>
                    <flux:subheading>{{ __('Harga dan dokumen SPR tidak berubah. Potongan UM dikurangkan dari termin terakhir yang belum dibayar.') }}</flux:subheading>
                </div>
                <flux:select wire:model="promoPilihId" :label="__('Promo')">
                    @foreach ($this->daftarPromo as $p)
                        <flux:select.option value="{{ $p->id }}">{{ $p->nama }} · {{ $p->labelJenis() }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="promoPilihId" />
                <flux:textarea wire:model="promoAlasan" rows="2" :label="__('Alasan')" placeholder="{{ __('mis. promo belum terinput saat SPR dibuat') }}" />
                <flux:error name="promoAlasan" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="filled" type="button">{{ __('Batal') }}</flux:button></flux:modal.close>
                    <flux:button variant="primary" type="submit">{{ __('Lampirkan') }}</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="promo-lepas" class="md:w-lg">
            <form wire:submit="lepasPromo" class="space-y-4">
                <div>
                    <flux:heading size="lg">
                        {{ __('Lepas promo') }}
                        {{ $spr->daftarPromo->firstWhere('promo_penjualan_id', $promoLepasId)?->promoPenjualan?->nama ?? '' }}?
                    </flux:heading>
                    <flux:subheading>{{ __('Potongan dikembalikan ke termin terakhir yang belum dibayar. Promo lain di SPR ini tidak berubah.') }}</flux:subheading>
                </div>
                <flux:textarea wire:model="promoAlasan" rows="2" :label="__('Alasan')" />
                <flux:error name="promoAlasan" />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="filled" type="button">{{ __('Batal') }}</flux:button></flux:modal.close>
                    <flux:button variant="danger" type="submit">{{ __('Lepas promo') }}</flux:button>
                </div>
            </form>
        </flux:modal>

    </div>
</section>
