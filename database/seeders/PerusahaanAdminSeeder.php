<?php

namespace Database\Seeders;

use App\Models\Master\Perusahaan;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Data perusahaan + akun admin pertama.
 *
 * Audit keamanan 23 Des 2026 (K1, S6): seeder ini dulu menimpa sandi `admin` menjadi
 * "password" setiap kali dijalankan dan menyimpan hash sandi asli beberapa pengguna.
 * Sekarang akun admin hanya dibuat bila belum ada dan sandinya tidak pernah disentuh lagi;
 * pengguna lain dibuat lewat User Akses, bukan dari kode.
 */
class PerusahaanAdminSeeder extends Seeder
{
    public function run(): void
    {
        Perusahaan::updateOrCreate(
            ['kode_surat' => 'LMI'],
            [
                'nama' => 'PT Langit Membangun Indonesia',
                'logo' => null,
                'alamat' => null,
                'no_telepon' => null,
            ],
        );

        $admin = User::where('username', 'admin')->first();

        if (! $admin) {
            // Di production sandinya acak dan hanya ditampilkan sekali; di lokal/tes tetap "password".
            $sandi = app()->isProduction() ? Str::password(20) : 'password';

            $admin = User::create([
                'name' => 'Super Admin LMI',
                'username' => 'admin',
                'email' => 'admin@lmi.test',
                'password' => Hash::make($sandi),
                'email_verified_at' => now(),
                'is_aktif' => true,
            ]);

            if (app()->isProduction()) {
                $this->command?->warn("Akun admin dibuat. Sandi awal: {$sandi} — segera ganti setelah masuk.");
            }
        }

        if (! $admin->hasRole('super-admin')) {
            $admin->assignRole('super-admin');
        }
    }
}
