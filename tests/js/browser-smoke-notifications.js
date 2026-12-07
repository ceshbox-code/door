'use strict';
/* Уведомления (ТЗ 2.3) в Chromium с имитацией API: колокольчик и счётчик, число на иконке, список, отметка прочитанным,
   подписка устройства на push (браузерные функции push подменяются), выход из системы.
   Запуск:  PUBLIC_DIR=/путь/к/public node tests/js/browser-smoke-notifications.js   (нужны playwright и Chromium; сервер и БД не нужны) */
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const ROOT = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'));
const MIME = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.webmanifest': 'application/json' };
const PERMS = {
  director: ['work.view_all', 'work.review', 'work_types.view', 'rates.view', 'doors.view', 'doors.lookup', 'photos.view', 'finance.view_all', 'stats.view', 'reports.export', 'doors.grade', 'stock.view', 'prices.approve', 'sales.view_all'],
  manager: ['stock.view', 'prices.propose', 'sales.create', 'sales.void'],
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
    if (p === '/auth/me') out = { user: { id: 2, full_name: 'Тест', username: role, role }, permissions: PERMS[role], csrf_token: 'csrf' };
    else if (p === '/auth/logout') out = {};
    else if (p === '/notifications/unread-count') out = { count: st.items.filter(n => !n.read).length, enabled: st.enabled !== false };
    else if (p === '/notifications' && req.method() === 'GET') {
      const only = u.searchParams.get('unread') === '1'; const items = st.items.filter(n => !only || !n.read);
      out = { items, total: items.length, page: 1, per_page: 30, unread: st.items.filter(n => !n.read).length, enabled: true };
    } else if (/^\/notifications\/\d+\/read$/.test(p)) { const n = st.items.find(x => x.id === Number(p.split('/')[2])); if (n) n.read = true; out = { unread: st.items.filter(x => !x.read).length }; }
    else if (p === '/notifications/read-all') { st.items.forEach(n => { n.read = true; }); out = { unread: 0 }; }
    else if (p === '/push/config') out = { enabled: st.pushEnabled !== false, public_key: st.pushEnabled === false ? null : PUSH_KEY, message: st.pushEnabled === false ? (st.pushMessage || null) : null };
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
const lastBadge = page => page.evaluate(() => window.__badge[window.__badge.length - 1]);

(async () => {
  const srv = await serve(); const url = 'http://127.0.0.1:' + srv.address().port;
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  let ok = 0, failed = 0;
  const test = async (name, fn) => { try { await fn(); ok++; console.log('  ok  ' + name); } catch (e) { failed++; console.log('FAIL  ' + name + '\n      ' + (e.stack || e).split('\n').slice(0, 4).join('\n      ')); } };

  await test('колокольчик со счётчиком у директора; число на иконке = непрочитанные уведомления (а не очереди приёмки и цен)', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors } = await session(browser, 'director', st);
    await page.goto(url + '/#/home'); await page.waitForSelector('a.bell .count-badge');
    assert.strictEqual((await page.textContent('a.bell .count-badge')).trim(), '2');
    await page.waitForFunction(() => window.__badge.length > 0 && window.__badge[window.__badge.length - 1] === 2, null, { timeout: 8000 });
    assert.ok((await page.title()).startsWith('(2) '), await page.title());
    assert.strictEqual(await page.getAttribute('a.bell', 'aria-label'), 'Уведомления, непрочитанных: 2');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('колокольчик есть у мастера и менеджера; экран открывается для всех ролей', async () => {
    for (const role of ['master', 'manager']) {
      const st = { items: mkItems() };
      const { ctx, page, errors } = await session(browser, role, st);
      await page.goto(url + '/#/home'); await page.waitForSelector('a.bell');
      await page.click('a.bell'); await page.waitForFunction(() => location.hash === '#/notifications');
      await page.waitForSelector('.notif'); assert.strictEqual(await page.$$eval('.notif', e => e.length), 3, role);
      assert.deepStrictEqual(errors, [], role); await ctx.close();
    }
  });

  await test('список: непрочитанные выделены; фильтр; нажатие отмечает прочитанным, открывает раздел и уменьшает счётчик', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors, calls } = await session(browser, 'director', st);
    await page.goto(url + '/#/notifications'); await page.waitForSelector('.notif');
    assert.strictEqual(await page.$$eval('.notif.unread', e => e.length), 2);
    await page.selectOption('select[aria-label="Показать"]', '1'); await page.waitForFunction(() => document.querySelectorAll('.notif').length === 2);
    assert.strictEqual(calls.filter(c => c.path === '/notifications').pop().query.unread, '1');
    await page.click('.notif:has-text("Работа сдана на приёмку")');
    await page.waitForFunction(() => location.hash === '#/review');
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/notifications/3/read'));
    await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 1);
    assert.strictEqual((await page.textContent('a.bell .count-badge')).trim(), '1');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('«Прочитать все»: счётчик и число на иконке обнуляются', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors, calls } = await session(browser, 'director', st);
    await page.goto(url + '/#/notifications'); await page.waitForSelector('.notif.unread');
    await page.click('button:has-text("Прочитать все")');
    await page.waitForFunction(() => document.querySelectorAll('.notif.unread').length === 0);
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/notifications/read-all'));
    await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 0);
    assert.ok(!(await page.$('a.bell .count-badge')));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('новые уведомления подтягиваются без перезагрузки: обновление счётчика после события', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors } = await session(browser, 'director', st);
    await page.goto(url + '/#/home'); await page.waitForSelector('a.bell .count-badge');
    st.items.unshift({ id: 9, type: 'sale_created', type_name: 'Продажа', title: 'Продана дверь D-000020', body: '', link: '#/sales', created_at: new Date().toISOString(), read: false });
    await page.evaluate(() => window.DoorNotifications.refresh());
    await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 3);
    assert.strictEqual((await page.textContent('a.bell .count-badge')).trim(), '3');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('уведомления не включены на сервере (миграция 022 не применена): колокольчик скрыт, число на иконке — прежняя сумма очередей', async () => {
    const st = { items: [], enabled: false };
    const { ctx, page, errors } = await session(browser, 'director', st);
    await page.goto(url + '/#/home'); await page.waitForSelector('nav.menu');
    await page.waitForFunction(() => window.__badge.length > 0 && window.__badge[window.__badge.length - 1] === 12, null, { timeout: 8000 });   // 7 работ + 5 цен
    assert.ok(await page.$eval('a.bell', e => e.classList.contains('hidden')));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('push: включение подписывает устройство, отправляет подписку на сервер; выключение снимает её', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors, calls } = await session(browser, 'director', st, { push: true });
    await page.goto(url + '/#/settings'); await page.waitForSelector('button:has-text("Включить уведомления")');
    await page.click('button:has-text("Включить уведомления")');
    await page.waitForSelector('button:has-text("Выключить на этом устройстве")');
    const sub = calls.find(c => c.method === 'POST' && c.path === '/push/subscribe');
    assert.ok(sub, 'подписка отправлена на сервер');
    assert.strictEqual(sub.body.endpoint, 'https://fcm.googleapis.com/fcm/send/test-endpoint');
    assert.ok(sub.body.keys.p256dh && sub.body.keys.auth, 'ключи подписки переданы');
    assert.deepStrictEqual(await page.evaluate(() => window.__subOptions), { userVisibleOnly: true, keyLen: 65 });
    await page.click('button:has-text("Выключить на этом устройстве")');
    await page.waitForSelector('button:has-text("Включить уведомления")');
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/push/unsubscribe' && c.body.endpoint.includes('test-endpoint')));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('push: сервер без поддержки — понятное сообщение, подписка не создаётся', async () => {
    const st = { items: mkItems(), pushEnabled: false, pushMessage: 'Таблицы уведомлений в базе данных: Таблиц нет: примените миграцию 022_notifications.sql.' };
    const { ctx, page, errors, calls } = await session(browser, 'director', st, { push: true });
    await page.goto(url + '/#/settings'); await page.waitForSelector('button:has-text("Включить уведомления")');
    await page.click('button:has-text("Включить уведомления")'); await page.waitForSelector('.alert.err');
    assert.ok((await page.textContent('.alert.err')).includes('примените миграцию 022'), 'причина от сервера показана');
    assert.ok(!calls.some(c => c.path === '/push/subscribe'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('push: после входа подписка привязывается к текущему пользователю, при выходе — отвязывается до выхода', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors, calls } = await session(browser, 'master', st, { push: true });
    await page.goto(url + '/#/settings'); await page.waitForSelector('button:has-text("Включить уведомления")');
    await page.click('button:has-text("Включить уведомления")'); await page.waitForSelector('button:has-text("Выключить на этом устройстве")');
    calls.length = 0;
    await page.evaluate(() => window.DoorPush.sync()); await page.waitForTimeout(200);
    assert.ok(calls.some(c => c.method === 'POST' && c.path === '/push/subscribe'), 'sync привязывает подписку к текущему пользователю');
    calls.length = 0;
    await page.click('nav.menu a:has-text("Выйти")');
    await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 0, null, { timeout: 8000 });
    const iu = calls.findIndex(c => c.path === '/push/unsubscribe'), il = calls.findIndex(c => c.path === '/auth/logout');
    assert.ok(iu >= 0, 'при выходе подписка отвязана на сервере');
    assert.ok(il >= 0 && iu < il, 'отвязка идёт до выхода');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('экран «Уведомления» без переключателя push: ссылка на «Настройки»', async () => {
    const st = { items: mkItems() };
    const { ctx, page, errors } = await session(browser, 'director', st, { push: true });
    await page.goto(url + '/#/notifications'); await page.waitForSelector('.notif');
    assert.ok(!(await page.$('button:has-text("Включить уведомления")')), 'переключатель переехал в настройки');
    await page.click('a:has-text("Настройки уведомлений")'); await page.waitForFunction(() => location.hash === '#/settings');
    await page.waitForSelector('button:has-text("Включить уведомления")');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await browser.close(); srv.close();
  console.log('\n' + ok + ' из ' + (ok + failed) + ' проверок пройдено');
  process.exit(failed ? 1 : 0);
})();
