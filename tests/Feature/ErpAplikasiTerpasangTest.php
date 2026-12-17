<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * ERP dipasang sebagai aplikasi / pintasan di ponsel (17 Des 2026).
 *
 * Seperti DBOS, syaratnya tiga: manifest yang ditautkan, ikon 192 dan 512 piksel,
 * serta service worker yang terdaftar — kalau salah satu hilang, peramban diam saja.
 * ERP dan DBOS masing-masing membawa manifest sendiri; kalau tertukar, peramban
 * menawarkan memasang dengan nama dan ikon yang salah.
 */
function manifestErp(): array
{
    return json_decode(file_get_contents(public_path('erp-app/manifest.json')), true, flags: JSON_THROW_ON_ERROR);
}

it('menautkan manifest dan mendaftarkan service worker di halaman masuk dan halaman ERP', function () {
    $this->seed();
    $user = User::factory()->create();
    $user->assignRole('super-admin');

    $masuk = $this->get(route('login'))->assertOk()->getContent();
    $dashboard = $this->actingAs($user)->followingRedirects()->get(route('dashboard'))->assertOk()->getContent();

    foreach ([$masuk, $dashboard] as $html) {
        expect($html)->toContain('/erp-app/manifest.json')
            ->and($html)->toContain("navigator.serviceWorker.register('/sw-erp.js'")
            ->and($html)->not->toContain('/dbos-app/manifest.json');
    }
});

it('tidak memasang penanda ERP di halaman DBOS', function () {
    $html = $this->get(route('dbos.login'))->assertOk()->getContent();

    expect($html)->toContain('/dbos-app/manifest.json')
        ->and($html)->not->toContain('/erp-app/manifest.json')
        ->and($html)->not->toContain('sw-erp.js');
});

it('menyediakan berkas yang dirujuk manifest dan halaman', function () {
    expect(public_path('sw-erp.js'))->toBeFile()
        ->and(public_path('erp-app/offline.html'))->toBeFile()
        ->and(public_path('erp-app/icon-180.png'))->toBeFile();

    foreach (manifestErp()['icons'] as $ikon) {
        expect(public_path(ltrim($ikon['src'], '/')))->toBeFile();
    }
});

it('memakai ikon berukuran sesuai yang disebutkan, termasuk maskable', function () {
    $ukuran = [];

    foreach (manifestErp()['icons'] as $ikon) {
        [$lebar, $tinggi] = getimagesize(public_path(ltrim($ikon['src'], '/')));
        expect("{$lebar}x{$tinggi}")->toBe($ikon['sizes']);
        $ukuran[] = $lebar;
    }

    expect($ukuran)->toContain(192)->toContain(512)
        ->and(collect(manifestErp()['icons'])->firstWhere('purpose', 'maskable'))->not->toBeNull();
});

it('membuka dashboard sebagai aplikasi, dengan identitas yang berbeda dari DBOS', function () {
    $erp = manifestErp();
    $dbos = json_decode(file_get_contents(public_path('dbos-app/manifest.json')), true);

    expect($erp['start_url'])->toStartWith($erp['scope'])
        ->and($erp['start_url'])->toBe('/dashboard')
        ->and($erp['display'])->toBe('standalone')
        ->and($erp['id'])->not->toBe($dbos['id'])
        ->and($erp['short_name'])->not->toBe($dbos['short_name']);
});
