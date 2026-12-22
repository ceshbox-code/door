'use strict';
/* Уведомления (ТЗ 2.3): колокольчик со счётчиком в шапке, экран «Уведомления» для всех ролей и подписка устройства на push.
   Загружается после views.js и добавляет экран в Views. Число непрочитанных передаётся в app-badge.js (число на иконке приложения).
   Все данные приходят с сервера; здесь нет прав и правил: каждый пользователь получает только свои уведомления. */
(function (w) {
  const { h, clear, dt, errBox, alert, pager } = UI;
  const doc = w.document;
  const nav = w.navigator;

  // ------------------------------------------------------------------ счётчик и колокольчик

  let unread = 0, enabled = true, busy = false, timer = null, seen = false;
  const POLL_MS = 30000;

  function emit(count, active) {
    try { w.dispatchEvent(new CustomEvent('door-badge-count', { detail: { key: 'notifications', count: count, active: active } })); } catch (e) { /* ignore */ }
  }
  const bell = () => doc.querySelector('a.bell');

  function paint() {
    const a = bell();
    if (!a) return;
    a.classList.toggle('hidden', !enabled);
    let b = a.querySelector('.count-badge');
    const text = unread > 99 ? '99+' : (unread > 0 ? String(unread) : '');
    if (!text) { if (b) b.remove(); a.setAttribute('aria-label', 'Уведомления'); return; }
    if (!b) { b = h('span', { class: 'count-badge' }); a.appendChild(b); }
    if (b.textContent !== text) b.textContent = text;                         // без лишних перерисовок: наблюдатель за DOM не должен зациклиться
    a.setAttribute('aria-label', 'Уведомления, непрочитанных: ' + unread);
  }

  function setUnread(n) {
    unread = Math.max(0, Number(n) || 0);
    paint();
    emit(unread, enabled);
  }

  async function refresh() {
    if (busy || !bell() || (nav && nav.onLine === false)) return;
    busy = true;
    try {
      const res = await fetch('/api/v1/notifications/unread-count', { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json', 'X-Door-Poll': '1' } });
      if (res.status === 401) { unread = 0; paint(); emit(0, false); return; }
      if (res.ok) {
        const j = await res.json();
        if (j && j.success && j.data) { enabled = j.data.enabled !== false; setUnread(j.data.count); if (!enabled) emit(0, false); }
      }
    } catch (e) { /* связи нет: остаётся последнее число */ } finally { busy = false; }
  }

  let obs = null;
  new MutationObserver(() => {
    if (obs) return;
    obs = setTimeout(() => {
      obs = null;
      if (bell()) {
        paint();
        if (!seen) { seen = true; timer = setInterval(refresh, POLL_MS); refresh(); Push.sync(); }
      } else if (seen) {                                                    // вышли из системы: счётчик и число на иконке сбрасываются
        seen = false; clearInterval(timer); timer = null; unread = 0; emit(0, false);
      }
    }, 100);
  }).observe(doc.body, { childList: true, subtree: true });
  doc.addEventListener('visibilitychange', () => { if (!doc.hidden) refresh(); });
  w.addEventListener('online', refresh);
  w.addEventListener('hashchange', refresh);

  // ------------------------------------------------------------------ push на устройство

  const urlB64ToBytes = s => {
    const pad = '='.repeat((4 - s.length % 4) % 4);
    const raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, c => c.charCodeAt(0));
  };
  const isApple = /iPhone|iPad|iPod/.test(nav.userAgent || '');
  const standalone = () => (nav.standalone === true) || (w.matchMedia && w.matchMedia('(display-mode: standalone)').matches);

  const Push = {
    supported: () => 'serviceWorker' in nav && 'PushManager' in w && 'Notification' in w,

    /** Состояние для экрана: unsupported | needs-install | denied | off | on, плюс причина отказа сервера. */
    async state() {
      if (!Push.supported()) return { code: isApple && !standalone() ? 'needs-install' : 'unsupported' };
      if (Notification.permission === 'denied') return { code: 'denied' };
      let sub = null;
      try { const reg = await nav.serviceWorker.ready; sub = await reg.pushManager.getSubscription(); } catch (e) { /* ignore */ }
      return { code: sub && Notification.permission === 'granted' ? 'on' : 'off' };
    },

    async enable() {
      const cfg = await Api.get('/push/config');
      if (!cfg.enabled || !cfg.public_key) throw new Error((cfg && cfg.message) || 'Push-уведомления на сервере ещё не настроены. Обратитесь к администратору. Уведомления внутри приложения (колокольчик) работают.');
      const perm = await Notification.requestPermission();
      if (perm !== 'granted') throw new Error('Разрешение на уведомления не выдано. Его можно включить в настройках браузера или телефона.');
      const reg = await nav.serviceWorker.ready;
      let sub = await reg.pushManager.getSubscription();
      const key = urlB64ToBytes(cfg.public_key);
      if (sub && sub.options && sub.options.applicationServerKey) {
        const cur = new Uint8Array(sub.options.applicationServerKey);
        if (cur.length !== key.length || cur.some((b, i) => b !== key[i])) { await sub.unsubscribe(); sub = null; }     // ключи сервера изменились
      }
      if (!sub) sub = await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
      await Api.post('/push/subscribe', sub.toJSON());
    },

    async disable() {
      const reg = await nav.serviceWorker.ready;
      const sub = await reg.pushManager.getSubscription();
      if (!sub) return;
      try { await Api.post('/push/unsubscribe', { endpoint: sub.endpoint }); } catch (e) { /* подписка всё равно снимается на устройстве */ }
      await sub.unsubscribe();
    },

    /** После входа: если устройство уже подписано, привязываем подписку к текущему пользователю (общий телефон). */
    async sync() {
      try {
        if (!Push.supported() || Notification.permission !== 'granted') return;
        const reg = await nav.serviceWorker.ready;
        const sub = await reg.pushManager.getSubscription();
        if (sub) await Api.post('/push/subscribe', sub.toJSON());
      } catch (e) { /* не критично: уведомления внутри приложения работают */ }
    },

    /** При выходе: сервер перестаёт слать этому пользователю на это устройство (подписка в браузере остаётся для следующего входа). */
    async detach() {
      try {
        if (!Push.supported()) return;
        const reg = await Promise.race([nav.serviceWorker.ready, new Promise((_, rej) => setTimeout(rej, 1500))]);
        const sub = await reg.pushManager.getSubscription();
        if (sub) await Promise.race([Api.post('/push/unsubscribe', { endpoint: sub.endpoint }), new Promise((_, rej) => setTimeout(rej, 2500))]);
      } catch (e) { /* ignore */ }
    },
  };

  // нажатие на системное уведомление и push при открытом окне
  if ('serviceWorker' in nav) {
    nav.serviceWorker.addEventListener('message', e => {
      const d = e.data || {};
      if (d.type === 'door-open' && typeof d.url === 'string') { w.location.hash = d.url.charAt(0) === '#' ? d.url : '#' + d.url; }
      if (d.type === 'door-open' || d.type === 'door-push') refresh();
    });
  }

  // ------------------------------------------------------------------ включение уведомлений (карточка для экрана «Настройки»)

  const STATE_TEXT = {
    on: 'Включены на этом устройстве: уведомления приходят, даже когда приложение закрыто.',
    off: 'Не включены на этом устройстве. Включите, чтобы получать уведомления, когда приложение закрыто.',
    denied: 'Заблокированы в настройках браузера или телефона. Разрешите уведомления для этого сайта, затем вернитесь сюда.',
    'needs-install': 'На iPhone уведомления работают только в приложении, добавленном на экран «Домой»: откройте сайт в Safari, нажмите «Поделиться» → «На экран “Домой”», запустите приложение оттуда и вернитесь сюда.',
    unsupported: 'Этот браузер не поддерживает push-уведомления. Уведомления внутри приложения (колокольчик) работают.',
  };

  /** Результат тестового уведомления для администратора: что создано и дошло ли до push-службы по каждому устройству. */
  function testResult(res) {
    const box = h('div', { style: 'margin-top:.6rem' });
    const p = res.push || {};
    box.appendChild(alert('ok', 'Тестовое уведомление создано: оно в списке «Уведомления» и в счётчике колокольчика.'));
    if (!p.available) {
      box.appendChild(alert('err', 'Push на сервере недоступен (нет поддержки OpenSSL или curl, либо не применена миграция уведомлений). Уведомление внутри приложения работает.'));
    } else if (!p.subscriptions) {
      box.appendChild(h('p', { class: 'muted' }, 'У вас нет устройств с включёнными push-уведомлениями. Включите их выше на нужном устройстве и повторите.'));
    } else {
      box.appendChild(h('ul', { class: 'plain' }, p.results.map(r => h('li', {},
        h('strong', {}, r.device), ': ', r.note, r.ok ? '' : ' (код ' + r.status + ')'))));
      if (p.results.some(r => r.ok)) box.appendChild(h('p', { class: 'muted' }, 'Если сообщение не появилось на устройстве за минуту, проверьте разрешения уведомлений и режим экономии заряда на телефоне.'));
    }
    return box;
  }

  /** Результат проверки готовности push на сервере (для администратора): каждая проверка с отметкой и причиной. */
  function diagnoseResult(res) {
    const box = h('div', { style: 'margin-top:.6rem' });
    box.appendChild(res.ok ? alert('ok', 'Push на сервере готов к работе. Если сообщения всё равно не приходят, нажмите «Тестовое уведомление» и посмотрите ответ push-службы по устройству.')
      : alert('err', 'Push на сервере пока не готов. Исправьте отмеченное ниже и повторите проверку.'));
    box.appendChild(h('ul', { class: 'plain' }, res.checks.map(c => h('li', {}, (c.ok ? '✅ ' : '❌ '), h('strong', {}, c.title), c.ok ? '' : ' — ' + c.detail))));
    return box;
  }

  /** Карточка «Уведомления» для экрана «Настройки»: включение и выключение на этом устройстве; администратору — тестовое уведомление. */
  async function pushCard(ctx) {
    const card = h('div', { class: 'card' });
    async function draw() {
      clear(card);
      const st = await Push.state();
      const msg = h('div');
      card.append(h('h2', { style: 'margin-top:0' }, 'Уведомления'),
        h('p', { class: 'muted' }, 'Сообщения о сданных работах, решениях по ним, ценах, продажах и выплатах: колокольчик в шапке, число на иконке приложения и push на устройство.'),
        h('h3', {}, 'На этом устройстве'), h('p', { class: 'muted' }, STATE_TEXT[st.code] || ''));
      const mk = (label, cls, fn) => {
        const b = h('button', { class: 'btn ' + cls, type: 'button' }, label);
        b.addEventListener('click', async () => {
          b.disabled = true; clear(msg);
          try { await fn(); await draw(); }
          catch (e) { b.disabled = false; msg.appendChild(alert('err', e && e.message ? e.message : 'Не удалось выполнить действие')); }
        });
        return b;
      };
      const row = h('div', { class: 'row' });
      if (st.code === 'off') row.appendChild(mk('Включить уведомления', '', Push.enable));
      if (st.code === 'on') row.appendChild(mk('Выключить на этом устройстве', 'secondary', Push.disable));
      row.appendChild(h('a', { class: 'btn secondary', href: '#/notifications' }, 'Открыть уведомления'));
      card.append(row, msg);
      if (ctx.permissions.includes('users.manage')) {                                  // только администратор
        const out = h('div');
        const t = h('button', { class: 'btn secondary', type: 'button' }, 'Тестовое уведомление');
        t.addEventListener('click', async () => {
          t.disabled = true; clear(out);
          try { const res = await Api.post('/notifications/test'); out.appendChild(testResult(res)); refresh(); }
          catch (e) { out.appendChild(errBox(e)); }
          t.disabled = false;
        });
        const dOut = h('div');
        const d = h('button', { class: 'btn secondary', type: 'button' }, 'Проверить push на сервере');
        d.addEventListener('click', async () => {
          d.disabled = true; clear(dOut).appendChild(h('p', { class: 'muted' }, 'Проверяем…'));
          try { clear(dOut).appendChild(diagnoseResult(await Api.get('/push/diagnose'))); } catch (e) { clear(dOut).appendChild(errBox(e)); }
          d.disabled = false;
        });
        card.append(h('h3', {}, 'Проверка (администратор)'),
          h('p', { class: 'muted' }, '«Проверить push на сервере» показывает, чего не хватает для push: расширения PHP, таблицы базы, ключи, доступ к push-службам. «Тестовое уведомление» отправляет сообщение вам самому: в приложение и на все ваши устройства с включёнными push, и показывает ответ push-службы по каждому устройству.'),
          h('div', { class: 'row' }, d, t), dOut, out);
      }
    }
    await draw();
    return card;
  }

  // ------------------------------------------------------------------ экран «Уведомления»

  async function notifications(ctx, root) {
    root.appendChild(h('h1', {}, 'Уведомления'));
    const list = h('div');
    const filter = h('select', { 'aria-label': 'Показать' }, h('option', { value: '' }, 'Все'), h('option', { value: '1' }, 'Непрочитанные'));
    const readAll = h('button', { class: 'btn secondary', type: 'button' }, 'Прочитать все');
    let page = 1;
    root.append(h('div', { class: 'card' }, h('div', { class: 'row' }, filter, readAll, h('a', { class: 'btn secondary', href: '#/settings' }, 'Настройки уведомлений'))), list);

    async function load() {
      clear(list).appendChild(h('p', { class: 'muted' }, 'Загрузка…'));
      try {
        const d = await Api.get('/notifications', { unread: filter.value, page, per_page: 30 });
        setUnread(d.unread);
        clear(list);
        if (!d.items.length) { list.appendChild(h('p', { class: 'muted' }, filter.value ? 'Непрочитанных уведомлений нет.' : 'Уведомлений пока нет.')); return; }
        const box = h('div', { class: 'card notif-list' });
        d.items.forEach(n => {
          const row = h('div', { class: 'notif' + (n.read ? '' : ' unread'), role: 'button', tabindex: '0' },
            h('div', { class: 'nmain' }, h('div', { class: 'nt' }, n.title), n.body ? h('div', { class: 'nb' }, n.body) : null,
              h('div', { class: 'muted nd' }, dt(n.created_at) + ' · ' + n.type_name)));
          const open = async () => {
            if (!n.read) { try { const r = await Api.post('/notifications/' + n.id + '/read'); setUnread(r.unread); } catch (e) { /* не критично */ } }
            if (n.link) w.location.hash = n.link; else load();
          };
          row.addEventListener('click', open);
          row.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(); } });
          box.appendChild(row);
        });
        list.appendChild(box);
        list.appendChild(pager(d.page, d.per_page, d.total, p => { page = p; load(); w.scrollTo(0, 0); }));
      } catch (e) { clear(list).appendChild(errBox(e)); }
    }

    filter.addEventListener('change', () => { page = 1; load(); });
    readAll.addEventListener('click', async () => {
      readAll.disabled = true;
      try { await Api.post('/notifications/read-all'); setUnread(0); await load(); } catch (e) { clear(list).appendChild(errBox(e)); }
      readAll.disabled = false;
    });
    load();
  }

  w.Views.notifications = notifications;
  w.DoorPush = Push;
  w.DoorNotifications = { refresh: refresh, pushCard: pushCard, _setUnread: setUnread };
})(window);
