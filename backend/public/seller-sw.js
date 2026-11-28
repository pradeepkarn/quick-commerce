/*
 * The seller app (/seller): installable, with a friendly page when the phone has no internet. Pages are never
 * stored, so orders, payments and products always come fresh from the server and nothing private stays on the
 * phone. Only the offline page and the app icon are kept.
 */
const CACHE = 'seller-app-v1';
const OFFLINE = '/offline.html';

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll([OFFLINE, '/icon-192.png'])).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(keys.filter((key) => key.startsWith('seller-app-') && key !== CACHE).map((key) => caches.delete(key))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    // Only page loads; everything else (Livewire, images, files) goes to the network as usual
    if (event.request.mode !== 'navigate') {
        return;
    }
    event.respondWith(fetch(event.request).catch(() => caches.match(OFFLINE)));
});
