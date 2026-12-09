/* 云叙台 PWA 轻量只读缓存（严格不缓存私密/后台/no-store 响应） */
const CACHE_NAME = 'yunxutai-pwa-v1';
const PRECACHE = [
  '/manifest.json',
  '/assets/css/app.css',
  '/assets/js/app.js',
  '/assets/favicon.svg'
];
const NEVER_CACHE_PREFIXES = [
  '/admin', '/manage', '/account', '/dashboard', '/families', '/archives',
  '/api/', '/login', '/register', '/logout', '/2fa', '/forgot-password',
  '/reset-password', '/verify-email', '/collect/', '/gathering/', '/media/', '/exhibitions/'
];

self.addEventListener('install', function (event) {
  event.waitUntil(
    caches.open(CACHE_NAME).then(function (cache) {
      return cache.addAll(PRECACHE).catch(function () { return null; });
    })
  );
  self.skipWaiting();
});

self.addEventListener('activate', function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(
        keys.filter(function (k) { return k !== CACHE_NAME; }).map(function (k) { return caches.delete(k); })
      );
    })
  );
  self.clients.claim();
});

self.addEventListener('fetch', function (event) {
  var req = event.request;
  if (req.method !== 'GET') return;
  var url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  for (var i = 0; i < NEVER_CACHE_PREFIXES.length; i++) {
    if (url.pathname.indexOf(NEVER_CACHE_PREFIXES[i]) === 0) {
      return;
    }
  }

  event.respondWith(
    fetch(req).then(function (resp) {
      if (resp && resp.status === 200 && resp.type === 'basic') {
        var cc = (resp.headers.get('Cache-Control') || '').toLowerCase();
        if (cc.indexOf('no-store') === -1 && cc.indexOf('private') === -1) {
          var copy = resp.clone();
          caches.open(CACHE_NAME).then(function (cache) { cache.put(req, copy); });
        }
      }
      return resp;
    }).catch(function () {
      return caches.match(req);
    })
  );
});
