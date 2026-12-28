<?php

namespace App\Providers;

use App\Models\Master\ProspectCustomer;
use App\Models\Master\Rumah;
use App\Models\Master\TipeRumah;
use App\Models\NotifikasiPerangkat;
use App\Observers\ProspectCustomerObserver;
use App\Observers\RumahObserver;
use App\Observers\TipeRumahObserver;
use App\Services\PushNotifikasiService;
use App\Support\ModeLihat;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Spatie\Activitylog\Models\Activity;

use function Livewire\on;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Satu antrean notifikasi HP per permintaan.
        $this->app->singleton(PushNotifikasiService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        Rumah::observe(RumahObserver::class);
        TipeRumah::observe(TipeRumahObserver::class);
        ProspectCustomer::observe(ProspectCustomerObserver::class);

        $this->registerNotifikasiHp();
        $this->jagaModeLihat();
    }

    /**
     * Kejadian yang terekam ikut dikirim ke HP penerimanya. Saat keluar, HP yang
     * diaktifkan di sesi itu dilepas — HP bersama tidak terus menerima notifikasi
     * milik orang yang sudah keluar.
     */
    /**
     * Penjaga pusat mode lihat (Advisor, 28 Des 2026): setiap penyimpanan/penghapusan data dan
     * setiap unggahan berkas ditolak, walau ada tombol aksi yang terlewat disembunyikan.
     */
    protected function jagaModeLihat(): void
    {
        $tolak = function (string $kejadian, array $data): void {
            $model = $data[0] ?? null;

            if ($model instanceof Model && ModeLihat::aktif() && ! ModeLihat::bolehDitulis($model)) {
                throw new AuthorizationException(ModeLihat::PESAN);
            }
        };

        Event::listen('eloquent.saving: *', $tolak);
        Event::listen('eloquent.deleting: *', $tolak);

        // Unggahan Livewire selalu diawali panggilan _startUpload — tolak sebelum berkas masuk.
        on('call', function ($component, string $method): void {
            if ($method === '_startUpload' && ModeLihat::aktif()) {
                throw new AuthorizationException(ModeLihat::PESAN);
            }
        });
    }

    protected function registerNotifikasiHp(): void
    {
        Activity::created(fn (Activity $kejadian) => app(PushNotifikasiService::class)->catat($kejadian));

        Event::listen(Logout::class, function (Logout $e): void {
            $hash = session('notifikasi_perangkat');
            if ($hash && $e->user) {
                NotifikasiPerangkat::where('endpoint_hash', $hash)->where('user_id', $e->user->getAuthIdentifier())->delete();
            }
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Format tanggal pakai bahasa Indonesia ("Senin", "Februari", dll).
        // Locale aplikasi ikut diset: Livewire mengeset ulang locale aplikasi di
        // setiap request update dan Carbon ikut, jadi kalau masih "en" waktu
        // relatif berubah jadi "23 hours from now" begitu tombol ditekan.
        app()->setLocale('id');
        Carbon::setLocale('id');
        CarbonImmutable::setLocale('id');

        $this->registerWorkingDayMacros();

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Macro hari kerja (skip Sabtu & Minggu, libur nasional belum dihandle).
     *
     * - $date->addWorkingDays(N) → tambah N hari kerja, skip weekend
     * - $date->isWorkingDay()    → true kalau bukan Sabtu/Minggu
     * - $date->nextWorkingDay()  → tanggal hari kerja berikutnya (besok kalau bukan weekend)
     */
    protected function registerWorkingDayMacros(): void
    {
        $addWorkingDays = function (int $days) {
            $date = $this->copy();
            while ($days > 0) {
                $date = $date->addDay();
                if (! $date->isWeekend()) {
                    $days--;
                }
            }

            return $date;
        };

        $isWorkingDay = fn () => ! $this->isWeekend();

        $nextWorkingDay = function () {
            $date = $this->copy()->addDay();
            while ($date->isWeekend()) {
                $date = $date->addDay();
            }

            return $date;
        };

        Carbon::macro('addWorkingDays', $addWorkingDays);
        Carbon::macro('isWorkingDay', $isWorkingDay);
        Carbon::macro('nextWorkingDay', $nextWorkingDay);

        CarbonImmutable::macro('addWorkingDays', $addWorkingDays);
        CarbonImmutable::macro('isWorkingDay', $isWorkingDay);
        CarbonImmutable::macro('nextWorkingDay', $nextWorkingDay);
    }
}
