// Service worker：讓 App 可以安裝到手機，沒網路時也能打開畫面、看儲存的行程。
// 網頁本體「先上網抓新版，抓不到才用快取」；打包後的程式檔（/assets/）檔名會變，直接用快取。
// 即時資料（/api/）和地圖圖磚一律不快取，避免看到舊的車輛位置。
const VERSION = 'v12';
const SHELL = `shell-${VERSION}`;
const ASSETS = `assets-${VERSION}`;
const SHELL_FILES = ['/', '/index.html', '/manifest.webmanifest', '/icons/icon.svg', '/icons/icon-192.png'];
const CDN_HOSTS = ['fonts.googleapis.com', 'fonts.gstatic.com'];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(SHELL).then((c) => c.addAll(SHELL_FILES)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => ![SHELL, ASSETS].includes(k)).map((k) => caches.delete(k))))
      .then(() => self.clients.claim()),
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);

  if (url.origin === location.origin) {
    if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/docs')) return;
    if (url.pathname.startsWith('/assets/')) {
      event.respondWith(cacheFirst(req, ASSETS));
      return;
    }
    event.respondWith(networkFirst(req));
    return;
  }
  if (CDN_HOSTS.includes(url.hostname)) event.respondWith(cacheFirst(req, ASSETS));
});

async function networkFirst(req) {
  const cache = await caches.open(SHELL);
  try {
    // no-cache：每次都問伺服器有沒有新版（沒變只回 304，很快）；更新程式後重新整理就會看到新版，不用清快取
    const res = await fetch(req, { cache: 'no-cache' });
    if (res.ok) cache.put(req, res.clone());
    return res;
  } catch {
    return (await cache.match(req)) || (req.mode === 'navigate' && (await cache.match('/'))) || Response.error();
  }
}

async function cacheFirst(req, name) {
  const cache = await caches.open(name);
  const hit = await cache.match(req);
  if (hit) return hit;
  const res = await fetch(req);
  if (res.ok || res.type === 'opaque') cache.put(req, res.clone());
  return res;
}
