/**
 * Service worker ERP LMI (17 Des 2026) — syarat agar ERP bisa dipasang sebagai
 * aplikasi / pintasan di ponsel.
 *
 * Lingkupnya seluruh situs ("/"). Halaman /dbos tetap dipegang service worker
 * DBOS bila sudah terpasang, karena lingkup yang lebih sempit yang menang.
 *
 * Yang di-cache hanya halaman "tidak ada koneksi" beserta ikonnya. Berkas
 * aplikasi sengaja TIDAK di-cache: sistemnya masih sering berubah, dan versi
 * lama yang nyangkut di ponsel jauh lebih merepotkan daripada memuat ulang
 * dari jaringan.
 */
const VERSI = 'erp-v1';
const HALAMAN_OFFLINE = '/erp-app/offline.html';
const BEKAL = [HALAMAN_OFFLINE, '/erp-app/icon-192.png'];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(VERSI)
            .then((cache) => cache.addAll(BEKAL))
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    // Hanya cache milik ERP yang dibersihkan — cache DBOS di asal yang sama dibiarkan.
    event.waitUntil(
        caches.keys()
            .then((kunci) => Promise.all(
                kunci.filter((k) => k.startsWith('erp-') && k !== VERSI).map((k) => caches.delete(k))
            ))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const req = event.request;

    // Hanya perpindahan halaman yang diberi jaring pengaman. Permintaan lain
    // (Livewire, unggahan, unduhan, gambar) dibiarkan apa adanya supaya
    // kegagalannya ditangani halaman itu sendiri, bukan disamarkan jadi halaman offline.
    if (req.mode !== 'navigate') {
        return;
    }

    event.respondWith(
        fetch(req).catch(() => caches.match(HALAMAN_OFFLINE))
    );
});
