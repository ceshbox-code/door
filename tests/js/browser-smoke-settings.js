'use strict';
/* Вкладка «Настройки» для всех ролей и тестовое уведомление администратора в Chromium с имитацией API.
   Запуск:  PUBLIC_DIR=/путь/к/public node tests/js/browser-smoke-settings.js   (нужны playwright и Chromium; сервер и БД не нужны) */
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const ROOT = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'));
const MIME = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.webmanifest': 'application/json' };
const PERMS = {
  director: ['work.view_all', 'work.review', 'work_types.view', 'rates.view', 'doors.view', 'doors.lookup', 'photos.view', 'finance.view_all', 'stats.view', 'reports.export', 'doors.grade', 'stock.view', 'prices.approve', 'sales.view_all'],
  manager: ['stock.view', 'prices.propose', 'sales.create', 'sales.void'],
  owner: ['users.manage', 'audit.view', 'work.view_all', 'finance.view_all', 'reports.export', 'stock.view', 'sales.view_all', 'work_types.view_all', 'rates.view', 'doors.view', 'doors.lookup', 'stats.view'],
  master: ['work.register', 'work.view_own', 'work_types.view', 'doors.lookup', 'finance.view_own'],
};
const PUSH_KEY = 'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';
const now = Date.now();
const mkItems = () => [
  { id: 3, type: 'work_submitted', type_name: 'Работа сдана', title: 'Работа сдана на приёмку', body: 'Мастер Иван: Ремонт двери, дверь D-000012', link: '#/review', created_at: new Date(now - 60e3).toISOString(), read: false },
  { id: 2, type: 'price_proposed', type_name: 'Цена на утверждение', title: 'Цена на утверждение', body: 'Дверь D-000009: 4 500,00 ₽ (Пётр)', link: '#/prices', created_at: new Date(now - 3600e3).toISOString(), read: false },
  { id: 1, type: 'sale_created', type_name: 'Продажа', title: 'Продана дверь D-000004', body: '9 000,00 ₽, Пётр', link: '#/sales', created_at: new Date(now - 86400e3).toISOString(), read: true },
];

function serve() {
  return new Promise(resolve => {
    const srv = http.createServer((req, res) => {
      let p = decodeURIComponent(req.url.split('?')[0]); if (p === '/') p = '/index.html';
      const f = path.join(ROOT, p);
      if (!f.startsWith(ROOT) || !fs.existsSync(f) || fs.statSync(f).isDirectory()) { res.writeHead(404); return res.end('nf'); }
      res.writeHead(200, { 'Content-Type': MIME[path.extname(f)] || 'application/octet-stream' }); fs.createReadStream(f).pipe(res);
    }).listen(0, '127.0.0.1', () => resolve(srv));
  });
}

async function session(browser, role, st, opts) {
  opts = opts || {};
  const ctx = await browser.newContext({ serviceWorkers: 'block', viewport: { width: 1100, height: 800 } });
  const page = await ctx.newPage();
  const errors = [], calls = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push('console: ' + m.text()); });
  await page.addInitScript(({ withPush, perm }) => {
    window.__badge = [];
    navigator.setAppBadge = n => { window.__badge.push(n); return Promise.resolve(); };
    navigator.clearAppBadge = () => { window.__badge.push(0); return Promise.resolve(); };
    if (withPush) {                                                       // имитация подписки на push (настоящая требует службу push браузера)
      let sub = null;
      const fakeReg = { pushManager: {
        getSubscription: () => Promise.resolve(sub),
        subscribe: o => { window.__subOptions = { userVisibleOnly: o.userVisibleOnly, keyLen: new Uint8Array(o.applicationServerKey).length };
          sub = { endpoint: 'https://fcm.googleapis.com/fcm/send/test-endpoint', options: { applicationServerKey: o.applicationServerKey.buffer || o.applicationServerKey },
            toJSON: () => ({ endpoint: 'https://fcm.googleapis.com/fcm/send/test-endpoint', expirationTime: null, keys: { p256dh: 'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4', auth: 'BTBZMqHH6r4Tts7J_aSIgg' } }),
            unsubscribe: () => { sub = null; return Promise.resolve(true); } };
          return Promise.resolve(sub); } } };
      try { Object.defineProperty(navigator.serviceWorker, 'ready', { get: () => Promise.resolve(fakeReg), configurable: true }); } catch (e) { /* ignore */ }
      let permission = perm || 'default';
      try { Object.defineProperty(Notification, 'permission', { get: () => permission, configurable: true }); } catch (e) { /* ignore */ }
      Notification.requestPermission = () => { permission = 'granted'; return Promise.resolve('granted'); };
    }
  }, { withPush: !!opts.push, perm: opts.perm });
  await page.route('**/api/v1/**', async route => {
    const req = route.request(), u = new URL(req.url()), p = u.pathname.replace('/api/v1', '');
    let body = null; try { body = req.postData() ? JSON.parse(req.postData()) : null; } catch (e) { /* ignore */ }
    calls.push({ method: req.method(), path: p, query: Object.fromEntries(u.searchParams), body });
    let out;
    if (p === '/auth/me') out = { user: { id: 2, full_name: 'Тест ' + role, username: 'login_' + role, role }, permissions: PERMS[role], csrf_token: 'csrf' };
    else if (p === '/auth/logout') out = {};
    else if (p === '/notifications/unread-count') out = { count: st.items.filter(n => !n.read).length, enabled: st.enabled !== false };
    else if (p === '/notifications' && req.method() === 'GET') {
      const only = u.searchParams.get('unread') === '1'; const items = st.items.filter(n => !only || !n.read);
      out = { items, total: items.length, page: 1, per_page: 30, unread: st.items.filter(n => !n.read).length, enabled: true };
    } else if (/^\/notifications\/\d+\/read$/.test(p)) { const n = st.items.find(x => x.id === Number(p.split('/')[2])); if (n) n.read = true; out = { unread: st.items.filter(x => !x.read).length }; }
    else if (p === '/notifications/read-all') { st.items.forEach(n => { n.read = true; }); out = { unread: 0 }; }
    else if (p === '/auth/config') out = { webauthn: { enabled: true }, captcha: { mode: 'off' } };
    else if (p === '/auth/webauthn/credentials') out = { items: [{ id: 1, label: 'iPhone', created_at: new Date(now - 864e5).toISOString(), last_used_at: null }] };
    else if (p === '/notifications/test') out = st.testResult || { notification_id: 5, push: { available: true, subscriptions: 2, results: [
      { device: 'iPhone, Safari', status: 201, ok: true, note: 'Принято push-службой' },
      { device: 'Windows, Яндекс Браузер', status: 410, ok: false, note: 'Подписка недействительна и удалена: включите уведомления на устройстве заново' }] } };
    else if (p === '/push/config') out = { enabled: st.pushEnabled !== false, public_key: st.pushEnabled === false ? null : PUSH_KEY, message: st.pushEnabled === false ? (st.pushMessage || null) : null };
    else if (p === '/push/diagnose') out = st.diagnose || { ok: true, checks: [{ key: 'openssl', title: 'Расширение PHP openssl', ok: true, detail: '' }] };
    else if (p === '/push/subscribe') out = { subscribed: true };
    else if (p === '/push/unsubscribe') out = { subscribed: false };
    else if (p === '/work-records/pending-count') out = { count: 7 };
    else if (p === '/prices/pending-count') out = { count: 5 };
    else if (p === '/work-types') out = { items: [], total: 0, page: 1, per_page: 200 };
    else if (p.startsWith('/work-records') && req.method() === 'GET') out = { items: [], total: 0, page: 1, per_page: 30, review_counts: { pending: 0, rejected: 0 } };
    else out = { items: [], counts: {}, money: {} };
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: out }) });
  });
  return { ctx, page, errors, calls };
}
const goSettings = async (page, role) => {
  const sel = ['master', 'manager'].includes(role) ? '.bottomnav a[data-p="settings"]' : 'nav.menu a[data-p="settings"]';
  await page.waitForSelector(sel); await page.click(sel);
  await page.waitForFunction(() => location.hash === '#/settings'); await page.waitForSelector('h1:has-text("Настройки")');
};

(async () => {
  const srv = await serve(); const url = 'http://127.0.0.1:' + srv.address().port;
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  let ok = 0, failed = 0;
  const test = async (name, fn) => { try { await fn(); ok++; console.log('  ok  ' + name); } catch (e) { failed++; console.log('FAIL  ' + name + '\n      ' + (e.stack || e).split('\n').slice(0, 4).join('\n      ')); } };

  for (const role of ['master', 'manager', 'director', 'owner']) {
    await test(`${role}: «Настройки» открываются из меню; есть учётная запись, вход, уведомления и приложение`, async () => {
      const st = { items: mkItems() };
      const { ctx, page, errors } = await session(browser, role, st, { push: true });
      const vp = ['master', 'manager'].includes(role) ? { width: 390, height: 780 } : { width: 1100, height: 800 };
      await page.setViewportSize(vp);
      await page.goto(url + '/#/home'); await goSettings(page, role);
      await page.waitForSelector('h2:has-text("Вход по отпечатку или лицу")'); await page.waitForSelector('h2:has-text("Уведомления")');
      const txt = await page.textContent('main');
      for (const s of ['Учётная запись', 'Тест ' + role, 'login_' + role, 'Приложение', 'Версия файлов', 'Обновить приложение', 'Выйти из системы', 'На этом устройстве']) assert.ok(txt.includes(s), role + ': нет «' + s + '»');
      assert.ok(txt.includes({ master: 'Мастер', manager: 'Менеджер', director: 'Директор', owner: 'Администратор' }[role]), 'роль показана');
      assert.ok(/Версия файлов\s*\d+/.test(txt), 'версия файлов: ' + txt.slice(txt.indexOf('Версия файлов'), txt.indexOf('Версия файлов') + 30));
      assert.strictEqual(await page.$('button:has-text("Тестовое уведомление")') !== null, role === 'owner', 'тестовое уведомление только у администратора');
      assert.deepStrictEqual(errors, [], role); await ctx.close();
    });
  }

  await test('биометрия перенесена: на главной карточки входа нет, в настройках есть (с устройствами и кнопками)', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors } = await session(browser, 'director', st, { push: true });
    await page.goto(url + '/#/home'); await page.waitForSelector('h1:has-text("Главная")'); await page.waitForTimeout(700);
    assert.ok(!(await page.textContent('main')).includes('Вход по отпечатку или лицу'), 'на главной карточки входа больше нет');
    await goSettings(page, 'director'); await page.waitForSelector('#bio-card');
    const txt = await page.textContent('#bio-card');
    assert.ok(txt.includes('iPhone') && txt.includes('Отключить'), 'список устройств с кнопкой «Отключить»');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('биометрия выключена на сервере: обычному пользователю — понятное пояснение', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors } = await session(browser, 'master', st, { push: true });
    await page.route('**/api/v1/auth/config', r => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: { webauthn: { enabled: false } } }) }));
    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(url + '/#/settings'); await page.waitForSelector('h2:has-text("Вход по отпечатку или лицу")');
    assert.ok((await page.textContent('main')).includes('на сервере не включён'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('включение и выключение уведомлений на устройстве — в настройках; кнопки работают', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors, calls } = await session(browser, 'manager', st, { push: true });
    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(url + '/#/home'); await goSettings(page, 'manager');
    await page.click('button:has-text("Включить уведомления")'); await page.waitForSelector('button:has-text("Выключить на этом устройстве")');
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/push/subscribe'));
    await page.click('button:has-text("Выключить на этом устройстве")'); await page.waitForSelector('button:has-text("Включить уведомления")');
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/push/unsubscribe'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('администратор: «Тестовое уведомление» показывает результат по каждому устройству', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors, calls } = await session(browser, 'owner', st, { push: true });
    await page.goto(url + '/#/home'); await goSettings(page, 'owner');
    await page.click('button:has-text("Тестовое уведомление")'); await page.waitForSelector('ul.plain li');
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/notifications/test'));
    const txt = await page.textContent('main');
    assert.ok(txt.includes('Тестовое уведомление создано'));
    assert.ok(txt.includes('iPhone, Safari: Принято push-службой'));
    assert.ok(txt.includes('Windows, Яндекс Браузер: Подписка недействительна') && txt.includes('(код 410)'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('тестовое уведомление: нет устройств с push / push на сервере недоступен — понятные пояснения', async () => {
    for (const [res, expected] of [[{ notification_id: 6, push: { available: true, subscriptions: 0, results: [] } }, 'нет устройств с включёнными push'], [{ notification_id: 7, push: { available: false, subscriptions: 0, results: [] } }, 'Push на сервере недоступен']]) {
      const st = { items: mkItems(), testResult: res };
      const { ctx, page, errors } = await session(browser, 'owner', st, { push: true });
      await page.goto(url + '/#/home'); await goSettings(page, 'owner');
      await page.click('button:has-text("Тестовое уведомление")'); await page.waitForSelector('main :text("Тестовое уведомление создано")');
      assert.ok((await page.textContent('main')).includes(expected), expected);
      assert.deepStrictEqual(errors, []); await ctx.close();
    }
  });

  await test('администратор: «Проверить push на сервере» показывает каждую проверку с причиной; готовый сервер — зелёный итог', async () => {
    const bad = { ok: false, checks: [
      { key: 'openssl', title: 'Расширение PHP openssl', ok: true, detail: '' },
      { key: 'tables', title: 'Таблицы уведомлений в базе данных', ok: false, detail: 'Таблиц нет: примените миграцию 022_notifications.sql (установщик релиза делает это сам, если запустить его ещё раз).' },
      { key: 'network', title: 'Доступ к push-службам из контейнера (fcm.googleapis.com)', ok: false, detail: 'Контейнер не может подключиться к push-службе (Could not resolve host).' }] };
    const st = { items: mkItems(), diagnose: bad };
    const { ctx, page, errors, calls } = await session(browser, 'owner', st, { push: true });
    await page.goto(url + '/#/home'); await goSettings(page, 'owner');
    await page.click('button:has-text("Проверить push на сервере")'); await page.waitForSelector('main :text("Push на сервере пока не готов")');
    assert.ok(calls.some(c => c.method === 'GET' && c.path === '/push/diagnose'));
    const txt = await page.textContent('main');
    assert.ok(txt.includes('✅ Расширение PHP openssl') && txt.includes('❌ Таблицы уведомлений в базе данных') && txt.includes('примените миграцию 022') && txt.includes('Could not resolve host'));
    st.diagnose = { ok: true, checks: [{ key: 'openssl', title: 'Расширение PHP openssl', ok: true, detail: '' }] };
    await page.click('button:has-text("Проверить push на сервере")'); await page.waitForSelector('main :text("Push на сервере готов к работе")');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('администратор: если push на сервере выключен, при включении показана причина от сервера', async () => {
    const st = { items: mkItems(), pushEnabled: false, pushMessage: 'Расширение PHP curl: Подключите расширение curl в PHP контейнера приложения.' };
    const { ctx, page, errors } = await session(browser, 'owner', st, { push: true });
    await page.goto(url + '/#/home'); await goSettings(page, 'owner');
    await page.click('button:has-text("Включить уведомления")'); await page.waitForSelector('.alert.err');
    assert.ok((await page.textContent('.alert.err')).includes('Подключите расширение curl'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('обычный пользователь: проверки сервера нет; при выключенном push — общий текст без технических подробностей', async () => {
    const st = { items: mkItems(), pushEnabled: false };
    const { ctx, page, errors } = await session(browser, 'manager', st, { push: true });
    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(url + '/#/home'); await goSettings(page, 'manager');
    assert.ok(!(await page.$('button:has-text("Проверить push на сервере")')));
    await page.click('button:has-text("Включить уведомления")'); await page.waitForSelector('.alert.err');
    assert.ok((await page.textContent('.alert.err')).includes('Обратитесь к администратору'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('выход из настроек и обновление приложения', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors, calls } = await session(browser, 'master', st, { push: true });
    await page.setViewportSize({ width: 390, height: 780 });
    await page.goto(url + '/#/home'); await goSettings(page, 'master');
    await page.evaluate(() => { window.__marker = 1; });
    await page.click('button:has-text("Обновить приложение")');
    await page.waitForFunction(() => window.__marker === undefined, null, { timeout: 8000 });         // страница перезагрузилась
    await page.waitForSelector('.bottomnav a[data-p="settings"]'); await page.click('.bottomnav a[data-p="settings"]');
    await page.waitForSelector('button:has-text("Выйти из системы")'); await page.click('button:has-text("Выйти из системы")');
    await page.waitForFunction(() => document.querySelector('form') && /Войти|Логин/.test(document.body.innerText), null, { timeout: 8000 });
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/auth/logout'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await browser.close(); srv.close();
  console.log('\n' + ok + ' из ' + (ok + failed) + ' проверок пройдено');
  process.exit(failed ? 1 : 0);
})();
