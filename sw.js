const CACHE = 'uvoria-v130';
const RELEASE = 'dev';
const RELEASE_CACHE = CACHE + '-' + RELEASE;
const APP_SHELL = [
  './',
  './index.html',
  './login.html',
  './privacy-policy.html',
  './personal-data-consent.html',
  './legal.css',
  './styles.css',
  './sidebar.css',
  './login.css',
  './pwa.css',
  './app.js',
  './question-builder.js',
  './login.js',
  './attempt-security.js',
  './pwa.js',
  './manifest.webmanifest',
  './favicon.png?v=4',
  './icons/urovia-mark.svg?v=1',
  './icons/urovia-mark-mono.svg?v=1',
  './icons/uvoria-app.svg?v=5',
  './icons/uvoria-maskable.svg?v=5',
  './apple-touch-icon.png',
  './icons/icon-180.png?v=5',
  './icons/icon-192.png?v=5',
  './icons/icon-512.png?v=5',
  './icons/icon-maskable-512.png?v=5'
];

async function precacheShell() {
  const cache = await caches.open(RELEASE_CACHE);
  // Only the offline document is required for navigation fallback. One
  // transient failure (e.g. an icon returning 503) must not abort registration.
  await cache.add('./offline.html');
  for (let i = 0; i < APP_SHELL.length; i += 4) {
    await Promise.allSettled(APP_SHELL.slice(i, i + 4).map(path => cache.add(path)));
  }
}

self.addEventListener('install', event => {
  event.waitUntil(precacheShell());
});

self.addEventListener('activate', event => {
  event.waitUntil(
    caches.keys()
      .then(keys => Promise.all(keys.filter(key => key.startsWith('uvoria-v') && key !== RELEASE_CACHE).map(key => caches.delete(key))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('message', event => {
  if (event.data?.type === 'SKIP_WAITING') {
    self.skipWaiting();
  }
});

self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET') return;

  const url = new URL(request.url);
  if (url.origin !== self.location.origin || url.pathname.includes('/api/') || url.pathname.startsWith('/downloads/android/')) {
    return;
  }

  if (url.pathname.endsWith('/version.json')) {event.respondWith(fetch(request,{cache:'no-store'}));return;}
  if (request.mode === 'navigate') {
    event.respondWith(
      fetch(request, { cache: 'no-store' })
        .then(response => response)
        .catch(async () => {
          const offline = await caches.match('./offline.html');
          return offline || Response.error();
        })
    );
    return;
  }

  event.respondWith(
    fetch(request)
      .then(response => {
        if (response.ok) {
          const copy = response.clone();
          caches.open(RELEASE_CACHE).then(cache => cache.put(request, copy));
        }
        return response;
      })
      .catch(() => caches.match(request))
  );
});
