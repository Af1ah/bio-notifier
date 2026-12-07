import { precacheAndRoute, cleanupOutdatedCaches, matchPrecache } from 'workbox-precaching';
import { registerRoute } from 'workbox-routing';
import { CacheFirst, NetworkOnly, StaleWhileRevalidate } from 'workbox-strategies';
import { ExpirationPlugin } from 'workbox-expiration';
import { CacheableResponsePlugin } from 'workbox-cacheable-response';
import { setCatchHandler } from 'workbox-routing';

// Precache the assets injected by vite-plugin-pwa
precacheAndRoute(self.__WB_MANIFEST || []);

// Clean up old caches
cleanupOutdatedCaches();

// Cache static assets (Filament CSS/JS, Fonts, Icons)
registerRoute(
  ({ request }) => request.destination === 'style' || request.destination === 'script' || request.destination === 'worker',
  new StaleWhileRevalidate({
    cacheName: 'static-resources',
    plugins: [
      new CacheableResponsePlugin({
        statuses: [0, 200],
      }),
    ],
  })
);

// Cache images and icons
registerRoute(
  ({ request, url }) => request.destination === 'image' && url.origin === self.location.origin && !url.pathname.includes('/punch-photos/'),
  new CacheFirst({
    cacheName: 'images',
    plugins: [
      new ExpirationPlugin({
        maxEntries: 50,
        maxAgeSeconds: 30 * 24 * 60 * 60, // 30 Days
      }),
    ],
  })
);

// Signed-in HTML contains session and CSRF state and must always come from the server.
// We match standard navigations, text/html requests, explicit Livewire headers, and any GET to our origin without a file extension (to catch Livewire prefetchHtml)
registerRoute(
  ({ request, url }) => {
    if (request.mode === 'navigate') return true;
    if (request.method === 'GET' && url.origin === self.location.origin) {
        if (request.headers.get('accept')?.includes('text/html')) return true;
        if (request.headers.has('x-livewire') || request.headers.has('x-livewire-navigate')) return true;
        if (!url.pathname.match(/\.[a-zA-Z0-9]+$/)) return true;
    }
    return false;
  },
  new NetworkOnly()
);

// Fallback handler when both network and cache fail
setCatchHandler(async ({ request, url }) => {
  let isPageRequest = request.mode === 'navigate' || 
                      request.headers.get('accept')?.includes('text/html') || 
                      request.headers.has('x-livewire') || 
                      request.headers.has('x-livewire-navigate') || 
                      (request.method === 'GET' && url.origin === self.location.origin && !url.pathname.match(/\.[a-zA-Z0-9]+$/));
  
  if (isPageRequest) {
    return await matchPrecache('/offline.html') ?? new Response('BioNotifier is offline.', {
      status: 503,
      headers: { 'Content-Type': 'text/plain; charset=utf-8' },
    });
  }
  return Response.error();
});

// Example for caching specific API requests with IndexedDB integration later
// registerRoute(
//   ({ url }) => url.pathname.startsWith('/api/dashboard'),
//   new NetworkFirst({
//     cacheName: 'api-responses',
//   })
// );

self.addEventListener('message', (event) => {
  if (event.data?.type === 'SKIP_WAITING') self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    await caches.delete('pages');
    await self.clients.claim();
  })());
});
