/* Pet Med Control - Service Worker
 * - Recebe as notificações push (mesmo com o site fechado)
 * - Botões "Administrado" e "Adiar" direto na notificação
 * - Cache do app para abrir rápido e mostrar uma página offline
 */
const VERSION = 'petmed-v3';
const SHELL = [
  'offline.html',
  'assets/app.css?v=2',
  'assets/app.js?v=2',
  'assets/icons/icon-192.png',
  'assets/icons/badge-96.png',
  'assets/img/med-placeholder.svg',
  'assets/img/pet-placeholder.svg',
];

self.addEventListener('install', (event) => {
  event.waitUntil(caches.open(VERSION).then((c) => c.addAll(SHELL)).then(() => self.skipWaiting()));
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);

  // Páginas: sempre da rede (dados atualizados); se cair a conexão, página offline
  if (req.mode === 'navigate') {
    event.respondWith(fetch(req).catch(() => caches.match('offline.html')));
    return;
  }
  if (url.origin !== self.location.origin || url.pathname.includes('/api/')) return;

  // Arquivos estáticos e fotos: cache primeiro, atualizando em segundo plano
  if (/\/(assets|uploads)\//.test(url.pathname)) {
    event.respondWith(
      caches.open(VERSION).then(async (cache) => {
        const cached = await cache.match(req);
        const network = fetch(req).then((res) => {
          if (res.ok) cache.put(req, res.clone());
          return res;
        }).catch(() => cached);
        return cached || network;
      })
    );
  }
});

// ------------------------------------------------------------------ push
self.addEventListener('push', (event) => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = { title: 'PetMed', body: event.data && event.data.text() }; }

  const options = {
    body: data.body || '',
    icon: data.icon || 'assets/icons/icon-192.png',
    badge: data.badge || 'assets/icons/badge-96.png',
    tag: data.tag || 'petmed',
    renotify: true,
    requireInteraction: !!(data.doseId || data.doseIds),
    vibrate: [300, 120, 300, 120, 300],
    timestamp: Date.now(),
    // uma dose (doseId/token) ou várias do mesmo horário (doseIds/tokens)
    data: {
      url: data.url || './',
      doseIds: data.doseIds || (data.doseId ? [data.doseId] : []),
      tokens: data.tokens || (data.token ? [data.token] : []),
    },
  };
  if (data.image) options.image = data.image;
  if (data.actions && 'actions' in Notification.prototype) options.actions = data.actions.slice(0, 2);

  event.waitUntil(Promise.all([
    self.registration.showNotification(data.title || 'PetMed', options),
    notifyClients({ type: 'refresh' }),
  ]));
});

self.addEventListener('notificationclick', (event) => {
  const n = event.notification;
  const d = n.data || {};
  const url = d.url;
  // compatível com notificações antigas (doseId/token)
  const ids = d.doseIds || (d.doseId ? [d.doseId] : []);
  const tokens = d.tokens || (d.token ? [d.token] : []);
  n.close();

  if ((event.action === 'done' || event.action === 'snooze') && ids.length && ids.length === tokens.length) {
    const endpoint = new URL('api/dose_action.php', self.registration.scope);
    event.waitUntil((async () => {
      const results = [];
      for (let i = 0; i < ids.length; i++) {
        const body = new URLSearchParams({ id: ids[i], t: tokens[i], action: event.action });
        try {
          results.push(await fetch(endpoint, { method: 'POST', body }).then((r) => r.json()));
        } catch (e) {
          results.push({ ok: false });
        }
      }
      const okCount = results.filter((j) => j.ok).length;
      if (!okCount) return openUrl(url);
      const many = ids.length > 1;
      await self.registration.showNotification(
        event.action === 'done' ? (many ? `✅ ${okCount} doses registradas` : '✅ Dose registrada') : (many ? '⏰ Lembretes adiados' : '⏰ Lembrete adiado'),
        {
          body: many ? (okCount < ids.length ? `${ids.length - okCount} não puderam ser registradas. Abra o app.` : 'Tudo certo.') : (results[0].msg || ''),
          icon: 'assets/icons/icon-192.png', badge: 'assets/icons/badge-96.png', tag: 'petmed-ack',
        }
      );
      await notifyClients({ type: 'refresh' });
    })());
    return;
  }
  event.waitUntil(openUrl(url || './'));
});

async function openUrl(url) {
  const target = new URL(url, self.registration.scope).href;
  const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
  for (const c of all) {
    if (c.url.startsWith(self.registration.scope) && 'focus' in c) {
      await c.focus();
      if ('navigate' in c) return c.navigate(target);
      return;
    }
  }
  return self.clients.openWindow(target);
}

async function notifyClients(msg) {
  const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
  all.forEach((c) => c.postMessage(msg));
}

// O navegador pode trocar a inscrição: registra a nova automaticamente
self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil(notifyClients({ type: 'resubscribe' }));
});
