{{-- The shop app (public/sw.js): installable, with a friendly page when offline. Chrome offers "Install" once per
     page load, so it is kept for the install card. --}}
<script>
    if ('serviceWorker' in navigator && ! window.shopAppWorker) {
        window.shopAppWorker = true;
        window.addEventListener('load', () => navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {}));
    }
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        window.shopInstallPrompt = event;
        window.dispatchEvent(new Event('shop-install-ready'));
    });
</script>
