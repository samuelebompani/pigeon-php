/* Pigeon service worker.
 *
 * Strategia:
 * - pagine e API: sempre dalla rete (nessun dato privato in cache);
 * - JS/CSS: network-first, con cache come fallback offline;
 * - immagini, icone, font e JSON Lottie: cache-first con aggiornamento in
 *   background;
 * - navigazione offline: pagina offline.html statica.
 *
 * I percorsi sono relativi a questo file, così lo scope segue BASE_URL
 * (es. /pigeon/).
 */

const VERSION = 'pigeon-v2';
const CACHE = `pigeon-static-${VERSION}`;
const OFFLINE_URL = './offline.html';
const ASSETS_PREFIX = new URL('./assets/', self.location).pathname;

const PRECACHE = [
  './offline.html',
  './assets/style.css',
  './assets/app.js',
  './assets/favicon.svg',
  './assets/icon-192.png',
  './assets/icon-512.png',
  './assets/apple-touch-icon.png',
  './assets/pip.svg',
  './assets/fonts/inter-latin-wght-normal.woff2',
  './assets/fonts/space-grotesk-latin-wght-normal.woff2',
  './assets/fonts/space-mono-latin-400-normal.woff2',
  './assets/fonts/space-mono-latin-700-normal.woff2',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(CACHE)
      .then((cache) => cache.addAll(PRECACHE))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(
        keys
          .filter((key) => key.startsWith('pigeon-static-') && key !== CACHE)
          .map((key) => caches.delete(key))
      ))
      .then(() => self.clients.claim())
  );
});

function cachePut(request, response) {
  if (!response || !response.ok) {
    return;
  }
  const copy = response.clone();
  caches.open(CACHE).then((cache) => cache.put(request, copy)).catch(() => {});
}

function networkFirst(request) {
  return fetch(request)
    .then((response) => {
      cachePut(request, response);
      return response;
    })
    .catch(() => caches.match(request).then((cached) => cached || Response.error()));
}

function cacheFirst(request) {
  return caches.match(request).then((cached) => {
    const network = fetch(request)
      .then((response) => {
        cachePut(request, response);
        return response;
      })
      .catch(() => cached || Response.error());
    return cached || network;
  });
}

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const data = event.notification.data || {};
  const target = typeof data.url === 'string' ? data.url : self.registration.scope;

  event.waitUntil((async () => {
    const allClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of allClients) {
      if (!('focus' in client)) {
        continue;
      }
      try {
        await client.focus();
      } catch (error) {
        // il client potrebbe non essere più focalizzabile
      }
      if (client.url !== target && 'navigate' in client) {
        try {
          await client.navigate(target);
        } catch (error) {
          // in caso di errore il client resta sulla pagina corrente
        }
      }
      return;
    }
    if (self.clients.openWindow) {
      await self.clients.openWindow(target);
    }
  })());
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET') {
    return;
  }

  const url = new URL(request.url);
  if (url.origin !== self.location.origin) {
    return;
  }

  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request).catch(() => caches.match(OFFLINE_URL).then((cached) => cached || Response.error()))
    );
    return;
  }

  if (!url.pathname.startsWith(ASSETS_PREFIX)) {
    return;
  }

  if (/\.(?:css|js)$/.test(url.pathname)) {
    event.respondWith(networkFirst(request));
    return;
  }

  event.respondWith(cacheFirst(request));
});
