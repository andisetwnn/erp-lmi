{{--
    Penanda aplikasi terpasang untuk ERP (17 Des 2026) — supaya ERP bisa dijadikan
    aplikasi/pintasan di HP.

    Terpisah dari partials/head karena berkas itu dipakai DBOS juga: tiap aplikasi
    membawa manifest-nya sendiri. Kalau tertukar, peramban menawarkan memasang
    dengan nama dan ikon yang salah.
--}}
<link rel="manifest" href="/erp-app/manifest.json">
<meta name="theme-color" content="#ffffff">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="ERP LMI">
<link rel="apple-touch-icon" sizes="180x180" href="/erp-app/icon-180.png">

<script>
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('/sw-erp.js', { scope: '/' })
                .catch((e) => console.warn('Service worker ERP gagal didaftarkan:', e));
        });
    }
</script>
