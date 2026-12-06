'use strict';
/* Кнопка «Не принято работ» у мастера и число на иконке приложения у директора (релиз 2.3) в Chromium с имитацией API.
   Запуск:  PUBLIC_DIR=/путь/к/public node tests/js/browser-smoke-badge.js   (нужны playwright и Chromium; сервер и БД не нужны) */
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const ROOT = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'));
const MIME = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.webmanifest': 'application/json' };
const DIRECTOR = ['work.view_all', 'work.review', 'work_types.view', 'work_types.view_all', 'rates.view', 'doors.view', 'doors.lookup', 'photos.view',
  'finance.view_all', 'stats.view', 'reports.export', 'doors.grade', 'stock.view', 'prices.approve', 'sales.view_all'];
const MASTER = ['work.register', 'work.view_own', 'work_types.view', 'doors.lookup', 'finance.view_own'];
const TYPES = [{ id: 1, name: 'Ремонт двери', unit: 'шт', category: 'repair', door_required: true, allow_multiple_per_door: false, requires_grade: true, is_active: true }];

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

async function session(browser, role, perms, st, viewport) {
  const ctx = await browser.newContext({ serviceWorkers: 'block', viewport: viewport || { width: 390, height: 780 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push('console: ' + m.text()); });
  await page.addInitScript(() => {            // имитация Badging API: запоминаем вызовы
    window.__badge = [];
    navigator.setAppBadge = n => { window.__badge.push(n); return Promise.resolve(); };
    navigator.clearAppBadge = () => { window.__badge.push(0); return Promise.resolve(); };
  });
  const calls = [];
  await page.route('**/api/v1/**', async route => {
    const req = route.request(), u = new URL(req.url()), p = u.pathname.replace('/api/v1', '');
    calls.push({ method: req.method(), path: p, query: Object.fromEntries(u.searchParams), poll: req.headers()['x-door-poll'] });
    let status = 200, out;
    if (p === '/auth/me') out = { user: { id: 2, full_name: 'Тест', username: role, role }, permissions: perms, csrf_token: 'csrf' };
    else if (p === '/auth/logout') out = {};
    else if (p === '/work-records/pending-count') { if (st.reviewStatus) status = st.reviewStatus; out = { count: st.review }; }
    else if (p === '/prices/pending-count') { if (st.pricesStatus) status = st.pricesStatus; out = { count: st.prices }; }
    else if (p === '/notifications/unread-count') out = { count: 0, enabled: false };     // миграция 022 не применена: используются счётчики приёмки и цен
    else if (p === '/work-types') out = { items: TYPES, total: 1, page: 1, per_page: 200 };
    else if (p === '/work-records' && req.method() === 'GET' && u.searchParams.get('review_status') === 'rejected') out = { items: [], total: 0, page: 1, per_page: 200, review_counts: { rejected: st.rejected || 0, pending: st.pendingMine || 0 } };
    else if (p.startsWith('/work-records') && req.method() === 'GET') out = { items: [], total: 0, page: 1, per_page: 30, review_counts: { pending: 0, rejected: 0 } };
    else if (p === '/stats/summary') out = { counts: {}, money: {} };
    else if (p === '/stats/warehouse') out = { period: {}, stock: [], pending_prices: st.prices, sales: { count: 0, revenue: '0.00', voided: 0, by_grade: [], by_manager: [] } };
    else out = { items: [] };
    return route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(status >= 400 ? { success: false, error: { code: 'X', message: 'x' } } : { success: true, data: out }) });
  });
  return { ctx, page, errors, calls };
}
const lastBadge = page => page.evaluate(() => window.__badge[window.__badge.length - 1]);
const rect = (page, sel) => page.$eval(sel, e => { const r = e.getBoundingClientRect(); return { top: r.top, bottom: r.bottom, left: r.left, right: r.right, height: r.height }; });

(async () => {
  const srv = await serve(); const url = 'http://127.0.0.1:' + srv.address().port;
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  let ok = 0, failed = 0;
  const test = async (name, fn) => { try { await fn(); ok++; console.log('  ok  ' + name); } catch (e) { failed++; console.log('FAIL  ' + name + '\n      ' + (e.stack || e).split('\n').slice(0, 4).join('\n      ')); } };

  for (const vp of [{ width: 390, height: 780 }, { width: 360, height: 640 }, { width: 600, height: 900 }]) {
    await test(`мастер ${vp.width}x${vp.height}: кнопка «Не принято работ» стоит над нижней навигацией и не закрывает её кнопки`, async () => {
      const st = { rejected: 3, pendingMine: 1, review: 0, prices: 0 };
      const { ctx, page, errors } = await session(browser, 'master', MASTER, st, vp);
      await page.goto(url + '/#/register'); await page.waitForSelector('.dr-btn'); await page.waitForSelector('.bottomnav a');
      assert.ok((await page.textContent('.dr-btn')).includes('Не принято работ: 3'));
      const b = await rect(page, '.dr-btn'), n = await rect(page, '.bottomnav');
      assert.ok(b.bottom <= n.top + 0.5, `кнопка (низ ${b.bottom}) заходит на навигацию (верх ${n.top})`);
      assert.ok(await page.$eval('body', e => e.classList.contains('has-dr-btn')));
      const hits = await page.$$eval('.bottomnav a', links => links.map(a => { const r = a.getBoundingClientRect(); const el = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return !!el && a.contains(el); }));
      assert.ok(hits.length >= 3 && hits.every(Boolean), 'каждая кнопка навигации доступна для нажатия: ' + hits.join());
      const pad = await page.$eval('main', e => parseFloat(getComputedStyle(e).paddingBottom));
      assert.ok(pad >= n.height + b.height + 12, `нижний отступ страницы ${pad}px меньше нужных ${n.height + b.height + 12}px`);
      assert.deepStrictEqual(errors, []); await ctx.close();
    });
  }

  await test('мастер на компьютере (без нижней навигации): кнопка у нижнего края окна, страница получает отступ', async () => {
    const st = { rejected: 2, review: 0, prices: 0 };
    const { ctx, page, errors } = await session(browser, 'master', MASTER, st, { width: 1280, height: 800 });
    await page.goto(url + '/#/register'); await page.waitForSelector('.dr-btn');
    assert.strictEqual(await page.$eval('.dr-btn', e => e.style.bottom), '');
    const b = await rect(page, '.dr-btn'); assert.ok(800 - b.bottom >= 8 && 800 - b.bottom <= 40, 'отступ от низа окна ' + (800 - b.bottom));
    assert.ok(await page.$eval('main', e => parseFloat(getComputedStyle(e).paddingBottom)) >= 90);
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('мастер: когда не принятых работ нет, кнопки и отступа нет', async () => {
    const st = { rejected: 0, pendingMine: 0, review: 0, prices: 0 };
    const { ctx, page, errors } = await session(browser, 'master', MASTER, st);
    await page.goto(url + '/#/register'); await page.waitForSelector('.bottomnav a'); await page.waitForTimeout(500);
    assert.ok(!(await page.$('.dr-btn'))); assert.ok(!(await page.$eval('body', e => e.classList.contains('has-dr-btn'))));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('директор: число на иконке = работы на приёмке + цены на утверждении, обновляется и снимается', async () => {
    const st = { review: 2, prices: 3 };
    const { ctx, page, errors, calls } = await session(browser, 'director', DIRECTOR, st, { width: 1100, height: 800 });
    await page.goto(url + '/#/home');
    await page.waitForFunction(() => window.__badge.length > 0 && window.__badge[window.__badge.length - 1] === 5, null, { timeout: 8000 });
    assert.strictEqual(await lastBadge(page), 5);
    assert.ok((await page.title()).startsWith('(5) '), 'заголовок вкладки: ' + await page.title());
    st.prices = 1; await page.evaluate(() => window.StockUI.refreshBadge()); await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 3);
    st.review = 0; await page.evaluate(() => window.DoorReviewBadge.refresh()); await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 1);
    st.prices = 0; await page.evaluate(() => window.StockUI.refreshBadge()); await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 0);
    assert.ok(!(await page.title()).startsWith('('), 'при нуле число в заголовке пропадает');
    const seq = await page.evaluate(() => window.__badge);
    assert.ok(seq.every((v, i) => i === 0 || v !== seq[i - 1]), 'одинаковое значение повторно не отправляется: ' + seq.join());
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('директор: свёрнутое окно — число обновляется фоновым опросом без продления сессии; 403 источника снимает его вклад', async () => {
    const st = { review: 1, prices: 1 };
    const { ctx, page, errors, calls } = await session(browser, 'director', DIRECTOR, st, { width: 1100, height: 800 });
    await page.goto(url + '/#/home'); await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 2, null, { timeout: 8000 });
    st.review = 4; st.prices = 2;
    await page.evaluate(() => { Object.defineProperty(document, 'visibilityState', { get: () => 'hidden', configurable: true }); return window.DoorAppBadge._pollHidden(); });
    await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 6);
    const polls = calls.filter(c => c.path.endsWith('pending-count') && c.poll === '1');
    assert.ok(polls.length >= 2, 'фоновые запросы идут с X-Door-Poll');
    st.pricesStatus = 403; st.review = 4;
    await page.evaluate(() => window.DoorAppBadge._pollHidden()); await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 4);
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('выход из системы снимает число с иконки', async () => {
    const st = { review: 2, prices: 3 };
    const { ctx, page, errors } = await session(browser, 'director', DIRECTOR, st, { width: 1100, height: 800 });
    await page.goto(url + '/#/home'); await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 5, null, { timeout: 8000 });
    await page.click('nav.menu a:has-text("Выйти")');
    await page.waitForFunction(() => window.__badge[window.__badge.length - 1] === 0, null, { timeout: 8000 });
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('чистая логика: сумма только по подтверждённым источникам, мусор игнорируется, подпись 99+', async () => {
    const st = { review: 0, prices: 0 };
    const { ctx, page } = await session(browser, 'director', DIRECTOR, st, { width: 1100, height: 800 });
    await page.goto(url + '/#/home'); await page.waitForSelector('nav.menu');
    const r = await page.evaluate(() => {
      const t = window.DoorAppBadge._total;
      return [t({ a: { count: 3, active: true }, b: { count: 4, active: false } }), t({ a: { count: -2, active: true }, b: { count: 'x', active: true } }), t({ a: { count: 2.9, active: true } }), t({}),
        window.DoorAppBadge._format(100), window.DoorAppBadge._format(7)];
    });
    assert.deepStrictEqual(r, [3, 0, 2, 0, '99+', '7']); await ctx.close();
  });

  await browser.close(); srv.close();
  console.log('\n' + ok + ' из ' + (ok + failed) + ' проверок пройдено');
  process.exit(failed ? 1 : 0);
})();
