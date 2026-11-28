/*
 * Khilauna Maker app (docs/prompts/artisan-makers.md, app layout U2): makes the maker pages installable and shows a
 * friendly page when the phone has no internet. Pages are never stored: they hold the maker's own money and orders,
 * so they always come fresh from the server. Only the offline page and the app icons are kept.
 */
const CACHE = 'khilauna-maker-v1';
const OFFLINE = '/maker-offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll([OFFLINE, '/icon-192.png'])).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key.startsWith('khilauna-maker-') && key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    // Only page loads; everything else (Livewire, photos, files) goes to the network as usual
    if (event.request.mode !== 'navigate') {
        return;
    }
    event.respondWith(fetch(event.request).catch(() => caches.match(OFFLINE)));
});
