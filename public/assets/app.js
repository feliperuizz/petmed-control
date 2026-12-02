/* Pet Med Control - front-end */
(() => {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const meta = (n) => (document.querySelector(`meta[name="${n}"]`) || {}).content || '';
  const CSRF = meta('csrf-token');
  const VAPID = meta('vapid-key');
  const store = {
    get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } },
    set(k, v) { try { localStorage.setItem(k, v); } catch (e) { /* modo privado */ } },
  };

  // ---------------------------------------------------------------- utilidades
  function toast(msg, type = 'success') {
    const box = $('#toastBox');
    if (!box) return alert(msg);
    const el = document.createElement('div');
    el.className = `toast align-items-center text-bg-${type} border-0`;
    el.setAttribute('role', 'status');
    el.innerHTML = `<div class="d-flex"><div class="toast-body"></div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast"></button></div>`;
    el.querySelector('.toast-body').textContent = msg;
    box.appendChild(el);
    const t = new bootstrap.Toast(el, { delay: 4000 });
    el.addEventListener('hidden.bs.toast', () => el.remove());
    t.show();
  }

  async function api(url, data, form = false) {
    const opts = { method: 'POST', headers: { 'X-CSRF-Token': CSRF }, credentials: 'same-origin' };
    if (form) {
      const fd = new URLSearchParams(data);
      fd.append('_csrf', CSRF);
      opts.body = fd;
    } else {
      opts.headers['Content-Type'] = 'application/json';
      opts.body = JSON.stringify(data);
    }
    const res = await fetch(url, opts);
    let j = {};
    try { j = await res.json(); } catch (e) { j = { ok: false, error: `Erro ${res.status}` }; }
    if (res.status === 401) { location.href = 'login.php'; }
    return j;
  }

  // ---------------------------------------------------------------- PWA / push
  const isIOS = /iphone|ipad|ipod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const isStandalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
  const pushSupported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

  let swReg = null;
  const swReady = ('serviceWorker' in navigator)
    ? navigator.serviceWorker.register('sw.js', { scope: './' }).then((r) => (swReg = r)).catch((e) => { console.warn('SW', e); return null; })
    : Promise.resolve(null);

  function b64ToUint8(base64) {
    const pad = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = atob((base64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from([...raw].map((c) => c.charCodeAt(0)));
  }

  function defaultDeviceName() {
    const ua = navigator.userAgent;
    const os = isIOS ? 'iPhone' : /Android/i.test(ua) ? 'Android' : /Windows/i.test(ua) ? 'Windows' : /Mac/i.test(ua) ? 'Mac' : /Linux/i.test(ua) ? 'Linux' : 'Aparelho';
    const br = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : '';
    return `${os}${br ? ' · ' + br : ''}`;
  }

  async function getSubscription() {
    const reg = await swReady;
    if (!reg || !pushSupported) return null;
    return reg.pushManager.getSubscription();
  }

  async function enablePush(deviceName) {
    if (!pushSupported) throw new Error(isIOS && !isStandalone
      ? 'No iPhone, primeiro adicione o PetMed à Tela de Início e abra pelo ícone.'
      : 'Este navegador não suporta notificações push.');
    if (!VAPID) throw new Error('Servidor sem chave VAPID configurada.');
    const perm = await Notification.requestPermission();
    if (perm !== 'granted') throw new Error('Permissão negada. Libere as notificações nas configurações do navegador.');
    const reg = await swReady;
    if (!reg) throw new Error('Service Worker indisponível (precisa de HTTPS).');
    await navigator.serviceWorker.ready;
    let sub = await reg.pushManager.getSubscription();
    if (!sub) {
      const timeout = new Promise((_, rej) => setTimeout(() => rej(new Error(
        'O serviço de push do navegador não respondeu. Verifique a internet, saia do modo anônimo e tente de novo.')), 20000));
      sub = await Promise.race([reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToUint8(VAPID) }), timeout]);
    }
    const name = deviceName || store.get('petmed-device-name') || defaultDeviceName();
    store.set('petmed-device-name', name);
    const r = await api('api/push.php', { action: 'subscribe', subscription: sub.toJSON(), device_name: name });
    if (!r.ok) throw new Error(r.error || 'Falha ao registrar o aparelho.');
    return r;
  }

  async function disablePush() {
    const sub = await getSubscription();
    if (sub) {
      await api('api/push.php', { action: 'unsubscribe', endpoint: sub.endpoint });
      await sub.unsubscribe();
    }
  }

  /** Garante que o servidor conhece a inscrição atual deste aparelho. */
  async function syncSubscription() {
    if (!pushSupported || Notification.permission !== 'granted') return false;
    const sub = await getSubscription();
    if (!sub) return false;
    const st = await api('api/push.php', { action: 'status', endpoint: sub.endpoint });
    if (st.ok && !st.registered) await enablePush();
    return true;
  }

  async function pushState() {
    if (!pushSupported) return 'unsupported';
    if (Notification.permission === 'denied') return 'denied';
    const sub = await getSubscription();
    return sub && Notification.permission === 'granted' ? 'on' : 'off';
  }

  // Mensagens do Service Worker
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', (ev) => {
      if (ev.data?.type === 'refresh') refreshDashboard();
      if (ev.data?.type === 'resubscribe') enablePush().catch(() => {});
    });
  }

  // Sino no topo + banner + convite no primeiro acesso
  async function initPushUi() {
    const state = await pushState();
    if (state === 'on') syncSubscription().catch(() => {});
    const off = state !== 'on';
    $('#bellDot')?.classList.toggle('d-none', !off);
    $('#pushBanner')?.classList.toggle('d-none', !off || state === 'unsupported' && !isIOS);

    const modalEl = $('#pushModal');
    if (modalEl && off && state !== 'denied' && !store.get('petmed-push-asked') && !location.pathname.endsWith('notificacoes.php')) {
      if (state === 'unsupported' && !isIOS) return;
      store.set('petmed-push-asked', '1');
      const modal = new bootstrap.Modal(modalEl);
      if (isIOS && !isStandalone) {
        $('#pushModalIos').classList.remove('d-none');
        $('#pushModalYes').textContent = 'Entendi';
        $('#pushModalYes').onclick = () => modal.hide();
      } else {
        $('#pushModalYes').onclick = async () => {
          try { await enablePush(); toast('Notificações ativadas! 🎉'); initPushUi(); } catch (e) { toast(e.message, 'danger'); }
          modal.hide();
        };
      }
      setTimeout(() => modal.show(), 800);
    }
  }

  // ---------------------------------------------------------------- painel
  let refreshing = false;
  async function refreshDashboard() {
    const box = $('#dashboard');
    if (!box || refreshing) return;
    refreshing = true;
    try {
      const res = await fetch(box.dataset.refresh, { credentials: 'same-origin', cache: 'no-store' });
      if (res.ok && !res.redirected) { box.innerHTML = await res.text(); updateCountdowns(); }
    } catch (e) { /* offline */ } finally { refreshing = false; }
  }

  function updateCountdowns() {
    $$('.countdown').forEach((el) => {
      const diff = Math.round((new Date(el.dataset.at) - Date.now()) / 60000);
      if (diff <= 0) { el.textContent = 'agora'; return; }
      el.textContent = diff < 60 ? `em ${diff} min` : `em ${Math.floor(diff / 60)}h${String(diff % 60).padStart(2, '0')}`;
    });
  }

  if ($('#dashboard')) {
    setInterval(refreshDashboard, 30000);
    setInterval(updateCountdowns, 20000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refreshDashboard(); });
  }

  // Botões rápidos das doses
  document.addEventListener('click', async (ev) => {
    const btn = ev.target.closest('[data-action][data-id]');
    if (!btn) return;
    ev.preventDefault();
    const action = btn.dataset.action;
    if (action === 'skip' && !confirm('Registrar que esta dose NÃO foi administrada?')) return;
    btn.disabled = true;
    const r = await api('api/dose_action.php', { id: btn.dataset.id, action }, true);
    toast(r.ok ? r.msg : r.error, r.ok ? 'success' : 'danger');
    if ($('#dashboard')) refreshDashboard(); else location.reload();
  });

  // ---------------------------------------------------------------- página de notificações
  async function initNotifPage() {
    if (!$('#supportList')) return;
    const nameInput = $('#deviceName');
    nameInput.value = store.get('petmed-device-name') || defaultDeviceName();

    const set = (key, ok, warn) => {
      const li = $(`[data-check="${key}"]`);
      li.className = ok ? 'ok' : warn ? 'warn' : 'bad';
      li.querySelector('i').className = 'bi ' + (ok ? 'bi-check-circle-fill' : warn ? 'bi-dash-circle' : 'bi-x-circle-fill');
    };
    const render = async () => {
      const state = await pushState();
      set('https', window.isSecureContext);
      set('sw', !!(await swReady));
      set('push', pushSupported);
      set('perm', pushSupported && Notification.permission === 'granted', pushSupported && Notification.permission === 'default');
      set('sub', state === 'on', state === 'off');
      $('#iosHint').classList.toggle('d-none', !(isIOS && !isStandalone));
      $('#unsupportedHint').classList.toggle('d-none', pushSupported || isIOS);
      $('#deniedHint').classList.toggle('d-none', state !== 'denied');
      $('#btnTestMe').disabled = state !== 'on';
      $('#btnDisable').classList.toggle('d-none', state !== 'on');
      $('#btnEnable').innerHTML = state === 'on' ? '<i class="bi bi-arrow-repeat"></i> Atualizar inscrição' : '<i class="bi bi-bell-fill"></i> Ativar notificações';
    };
    await render();

    $('#btnEnable').onclick = async () => {
      const btn = $('#btnEnable');
      btn.disabled = true;
      btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> Ativando…';
      try { const r = await enablePush(nameInput.value.trim()); toast(r.msg); } catch (e) { toast(e.message, 'danger'); }
      btn.disabled = false;
      render(); initPushUi();
    };
    $('#btnDisable').onclick = async () => { await disablePush(); toast('Desativado neste aparelho.', 'secondary'); render(); };
    $('#btnTestMe').onclick = async () => {
      const sub = await getSubscription();
      const r = await api('api/push.php', { action: 'test', endpoint: sub && sub.endpoint });
      toast(r.ok ? r.msg + ' Confira a notificação.' : (r.error || r.msg), r.ok ? 'success' : 'danger');
    };
    $('#btnTestDose') && ($('#btnTestDose').onclick = async () => {
      const btn = $('#btnTestDose');
      btn.disabled = true;
      const r = await api('api/push.php', { action: 'test_dose' });
      btn.disabled = false;
      $('#testResult').innerHTML = `<div class="alert alert-${r.ok ? 'success' : 'warning'} small mb-0"></div>`;
      $('#testResult div').textContent = (r.msg || r.error) + (r.errors && r.errors.length ? ' — ' + r.errors.join('; ') : '');
    });
    $('#btnTestAll') && ($('#btnTestAll').onclick = async () => {
      const r = await api('api/push.php', { action: 'test' });
      $('#testResult').innerHTML = `<div class="alert alert-${r.ok ? 'success' : 'warning'} small mb-0"></div>`;
      $('#testResult div').textContent = (r.msg || r.error) + (r.errors && r.errors.length ? ' — ' + r.errors.join('; ') : '');
    });
  }

  // Instalação (Android/desktop)
  let deferredPrompt = null;
  window.addEventListener('beforeinstallprompt', (e) => {
    e.preventDefault();
    deferredPrompt = e;
    $('#btnInstall')?.classList.remove('d-none');
  });
  document.addEventListener('click', async (e) => {
    if (!e.target.closest('#btnInstall') || !deferredPrompt) return;
    deferredPrompt.prompt();
    await deferredPrompt.userChoice;
    deferredPrompt = null;
    $('#btnInstall').classList.add('d-none');
  });
  if (isStandalone) { $('#installedMsg')?.classList.remove('d-none'); $('#installHowto')?.classList.add('d-none'); }

  // ---------------------------------------------------------------- ajustes: aparelhos e Alexa
  async function initSettings() {
    $$('[data-test-sub]').forEach((b) => b.addEventListener('click', async () => {
      const r = await api('api/push.php', { action: 'test', id: b.dataset.testSub });
      toast(r.ok ? r.msg : (r.errors?.[0] || r.msg || r.error), r.ok ? 'success' : 'danger');
    }));
    const sub = await getSubscription().catch(() => null);
    if (sub && window.crypto?.subtle) {
      const buf = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(sub.endpoint));
      const hex = [...new Uint8Array(buf)].map((x) => x.toString(16).padStart(2, '0')).join('');
      $(`[data-endpoint-hash="${hex}"] .this-device`)?.classList.remove('d-none');
    }

    const out = $('#haResult');
    const show = (r) => {
      if (!out) return toast(r.msg || r.error, r.ok ? 'success' : 'danger');
      out.innerHTML = `<div class="alert alert-${r.ok ? 'success' : 'danger'} py-2 small mb-0"></div>`;
      out.firstChild.textContent = r.msg || r.error || (r.ok ? 'OK' : 'Falhou');
    };
    $('#haTest') && ($('#haTest').onclick = async () => { show({ ok: true, msg: 'Testando… (salve antes se mudou algo)' }); show(await api('api/ha.php', { action: 'test_connection' })); });
    $('#haAnnounce') && ($('#haAnnounce').onclick = async () => { show({ ok: true, msg: 'Enviando anúncio…' }); show(await api('api/ha.php', { action: 'test_announce' })); });
    $('#haList') && ($('#haList').onclick = async () => {
      const box = $('#haDeviceList');
      box.innerHTML = '<div class="small text-body-secondary">Buscando…</div>';
      const r = await api('api/ha.php', { action: 'list_devices' });
      if (!r.ok) { box.innerHTML = ''; return show(r); }
      const ta = $('#haDevices');
      const current = new Set(ta.value.split(/\s+/).filter(Boolean));
      box.innerHTML = '<div class="small fw-semibold mb-1">Toque para adicionar/remover:</div><div class="d-flex flex-wrap gap-1"></div>';
      r.devices.forEach((d) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + (current.has(d.id) ? 'btn-primary' : 'btn-outline-secondary');
        b.textContent = `${d.name} (${d.id})`;
        b.onclick = () => {
          current.has(d.id) ? current.delete(d.id) : current.add(d.id);
          ta.value = [...current].join('\n');
          b.className = 'btn btn-sm ' + (current.has(d.id) ? 'btn-primary' : 'btn-outline-secondary');
        };
        box.lastChild.appendChild(b);
      });
    });
    const mode = $('#haMode');
    if (mode) { const f = () => $('#haServiceBox').classList.toggle('d-none', mode.value !== 'alexa_media'); mode.onchange = f; f(); }
    $$('[data-ha-retry]').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      const r = await api('api/ha.php', { action: 'retry', id: b.dataset.haRetry });
      toast(r.msg, r.ok ? 'success' : 'danger');
      setTimeout(() => location.reload(), 900);
    }));
  }

  // ---------------------------------------------------------------- formulário de remédio
  function initMedForm() {
    const form = $('#medForm');
    if (!form) return;
    const freq = $('#frequency');
    const list = $('#timesList');
    const presets = { '1x': ['08:00'], '2x': ['08:00', '20:00'], '3x': ['08:00', '14:00', '20:00'] };
    const addTime = (v = '12:00') => {
      const div = document.createElement('div');
      div.className = 'input-group time-chip';
      div.innerHTML = '<input type="time" class="form-control" name="times[]" required><button type="button" class="btn btn-outline-danger rm-time" title="Remover"><i class="bi bi-x"></i></button>';
      div.querySelector('input').value = v;
      list.appendChild(div);
    };
    const apply = (fromUser) => {
      const v = freq.value;
      const interval = v === 'interval';
      $('#timesBox').classList.toggle('d-none', interval);
      $('#intervalBox').classList.toggle('d-none', !interval);
      $$('input', $('#timesBox')).forEach((i) => (i.disabled = interval));
      $$('input', $('#intervalBox')).forEach((i) => (i.disabled = !interval));
      if (fromUser && presets[v]) { list.innerHTML = ''; presets[v].forEach(addTime); }
      $('#addTime').classList.toggle('d-none', v !== 'custom' && !!presets[v]);
    };
    freq.addEventListener('change', () => apply(true));
    apply(false);
    $('#addTime').onclick = () => { addTime(); if (presets[freq.value]) freq.value = 'custom'; apply(false); };
    list.addEventListener('click', (e) => {
      if (!e.target.closest('.rm-time')) return;
      if ($$('.time-chip', list).length > 1) { e.target.closest('.time-chip').remove(); if (presets[freq.value]) freq.value = 'custom'; apply(false); }
    });
    $('#wdAll').onclick = () => $$('.wd').forEach((c) => (c.checked = true));
    $('#wdWork').onclick = () => $$('.wd').forEach((c) => (c.checked = c.value >= 1 && c.value <= 5));
  }

  // Pré-visualização de foto
  const photoInput = $('#photoInput');
  if (photoInput) photoInput.addEventListener('change', () => {
    const f = photoInput.files[0];
    if (f) $('#photoPreview').src = URL.createObjectURL(f);
  });

  initPushUi();
  initNotifPage();
  initSettings();
  initMedForm();
  updateCountdowns();
  window.PetMed = { enablePush, disablePush, toast };
})();
