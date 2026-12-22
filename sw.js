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

const VERSION = 'pigeon-v5';
const CACHE = `pigeon-static-${VERSION}`;
const OFFLINE_URL = './offline.html';
const ASSETS_PREFIX = new URL('./assets/', self.location).pathname;

const PRECACHE = [
  './offline.html',
  './assets/style.css',
  './assets/app.js',
  './assets/vendor/pip-style.js',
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
    caches.open(CACHE).then((cache) => Promise.all(
      PRECACHE.map((url) => fetch(new Request(url, { cache: 'reload' })).then((response) => {
        if (!response.ok) {
          throw new Error(`Precache fallito: ${url}`);
        }
        return cache.put(url, response);
      }))
    )).then(() => self.skipWaiting())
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
  // no-cache rivalida con il server: dopo un deploy non riusiamo CSS/JS
  // rimasti nella cache HTTP del browser.
  return fetch(request, { cache: 'no-cache' })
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

function pushBase64UrlToBytes(value) {
  const normalized = String(value || '').replace(/-/g, '+').replace(/_/g, '/');
  const padded = normalized + '='.repeat((4 - normalized.length % 4) % 4);
  const raw = atob(padded);
  const bytes = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; i += 1) {
    bytes[i] = raw.charCodeAt(i);
  }
  return bytes;
}

self.addEventListener('push', (event) => {
  let data = {};
  if (event.data) {
    try {
      data = event.data.json();
    } catch (error) {
      try {
        data = { body: event.data.text() };
      } catch (textError) {
        data = {};
      }
    }
  }
  if (!data || typeof data !== 'object') {
    data = {};
  }

  const title = typeof data.title === 'string' && data.title !== '' ? data.title : 'Pigeon';
  const body = typeof data.body === 'string' ? data.body : '';
  let targetUrl;
  try {
    targetUrl = new URL(
      typeof data.url === 'string' && data.url !== '' ? data.url : './',
      self.registration.scope
    ).href;
  } catch (error) {
    targetUrl = self.registration.scope;
  }
  const options = {
    body,
    icon: new URL('./assets/icon-192.png', self.location.href).href,
    badge: new URL('./assets/icon-192.png', self.location.href).href,
    data: {
      url: targetUrl,
      type: typeof data.type === 'string' ? data.type : '',
    },
  };
  if (typeof data.tag === 'string' && data.tag !== '') {
    options.tag = data.tag;
    options.renotify = true;
  }

  event.waitUntil((async () => {
    // Se l'app è già in primo piano proprio su quella schermata, l'utente
    // sta già vedendo il contenuto: evitiamo una notifica ridondante.
    try {
      const target = new URL(targetUrl);
      const clientList = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
      for (const client of clientList) {
        if (client.visibilityState !== 'visible' || !client.focused) {
          continue;
        }
        const clientUrl = new URL(client.url);
        if (clientUrl.origin === target.origin
          && clientUrl.pathname === target.pathname
          && clientUrl.search === target.search) {
          return;
        }
      }
    } catch (error) {
      // in caso di errore mostriamo comunque la notifica
    }
    await self.registration.showNotification(title, options);
  })());
});

self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    try {
      const configUrl = new URL('./api/push.php?action=config', self.registration.scope).href;
      const response = await fetch(configUrl, {
        credentials: 'include',
        headers: { Accept: 'application/json' },
      });
      if (!response.ok) {
        return;
      }
      const config = await response.json();
      if (!config || typeof config.vapid_public !== 'string' || config.vapid_public === '') {
        return;
      }
      const subscription = await self.registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: pushBase64UrlToBytes(config.vapid_public),
      });
      const json = typeof subscription.toJSON === 'function' ? subscription.toJSON() : {};
      if (!json.endpoint || !json.keys || !json.keys.p256dh || !json.keys.auth) {
        return;
      }
      const subscribeUrl = new URL('./api/push.php', self.registration.scope).href;
      await fetch(subscribeUrl, {
        method: 'POST',
        credentials: 'include',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-Token': typeof config.csrf_token === 'string' ? config.csrf_token : '',
        },
        body: JSON.stringify({
          action: 'subscribe',
          subscription: {
            endpoint: json.endpoint,
            keys: { p256dh: json.keys.p256dh, auth: json.keys.auth },
          },
          locale: typeof config.locale === 'string' ? config.locale : undefined,
        }),
      });
    } catch (error) {
      // La pagina risincronizza la sottoscrizione al prossimo avvio.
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
