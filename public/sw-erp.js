/**
 * Service worker ERP LMI (17 Des 2026) — syarat agar ERP bisa dipasang sebagai
 * aplikasi / pintasan di ponsel.
 *
 * Lingkupnya seluruh situs ("/"). Halaman /dbos tetap dipegang service worker
 * DBOS bila sudah terpasang, karena lingkup yang lebih sempit yang menang.
 *
 * Sejak 22 Des 2026 juga menampilkan notifikasi HP (lihat bagian push di bawah).
 *
 * Yang di-cache hanya halaman "tidak ada koneksi" beserta ikonnya. Berkas
 * aplikasi sengaja TIDAK di-cache: sistemnya masih sering berubah, dan versi
 * lama yang nyangkut di ponsel jauh lebih merepotkan daripada memuat ulang
 * dari jaringan.
 */
const VERSI = 'erp-v2';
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

// Notifikasi ke HP (22 Des 2026): pesan dari ERP ditampilkan sebagai notifikasi
// HP — berbunyi dengan nada notifikasi HP dan bergetar, walau ERP sedang ditutup.
self.addEventListener('push', (event) => {
    let isi = {};
    try {
        isi = event.data ? event.data.json() : {};
    } catch (e) {
        isi = { isi: event.data ? event.data.text() : '' };
    }

    const judul = isi.judul || 'ERP LMI';
    const dasar = { body: isi.isi || '', tag: isi.tag || undefined, data: { url: isi.url || '/dashboard' } };

    // Setiap pesan WAJIB tampil: iPhone membatalkan langganan diam-diam bila pesan masuk
    // tanpa notifikasi. Kalau opsi tambahan ditolak browser, tampilkan versi sederhana.
    event.waitUntil(
        self.registration.showNotification(judul, {
            ...dasar,
            icon: '/erp-app/icon-192.png',
            badge: '/erp-app/badge-96.png',
            renotify: !! isi.tag,
            timestamp: isi.waktu || Date.now(),
            vibrate: [200, 100, 200],
        }).catch(() => self.registration.showNotification(judul, dasar))
    );
});

// Notifikasi diketuk: buka halamannya di jendela ERP yang sudah terbuka, atau buka baru.
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const tujuan = new URL(event.notification.data?.url || '/dashboard', self.location.origin).href;

    event.waitUntil((async () => {
        const jendela = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        const erp = jendela.find((w) => new URL(w.url).origin === self.location.origin && ! new URL(w.url).pathname.startsWith('/dbos'));
        if (erp) {
            await erp.focus();
            return erp.navigate ? erp.navigate(tujuan).catch(() => self.clients.openWindow(tujuan)) : null;
        }
        return self.clients.openWindow(tujuan);
    })());
});
