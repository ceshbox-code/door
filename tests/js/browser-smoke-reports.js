'use strict';
/* Интерфейс отчётов по складу и продажам и блока «Склад и продажи» на главной директора (ТЗ 2.2, 23.12) в Chromium с имитацией API.
   Запуск:  PUBLIC_DIR=/путь/к/public node tests/js/browser-smoke-reports.js   (нужны playwright и Chromium; сервер и БД не нужны) */
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const ROOT = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'));
const MIME = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.webmanifest': 'application/json' };
const DIRECTOR = ['work.view_all', 'work.review', 'work_types.view', 'work_types.view_all', 'work_types.manage', 'rates.view', 'rates.manage', 'doors.view', 'doors.lookup', 'photos.view',
  'finance.view_all', 'finance.manage', 'stats.view', 'reports.export', 'doors.grade', 'stock.view', 'prices.approve', 'sales.view_all'];
const TYPES = [{ id: 1, name: 'Ремонт двери', unit: 'шт', category: 'repair', door_required: true, allow_multiple_per_door: false, requires_grade: true, is_active: true }];
const WAREHOUSE = {
  period: { from: '2026-12-01', to: '2026-12-31', label: 'Текущий месяц', preset: 'this_month' },
  stock: [
    { location: 'main_warehouse', name: 'Главный склад', total: 4, priced: 0, approved_sum: '0.00', grades: { commercial: 4 } },
    { location: 'small_warehouse', name: 'Малый склад', total: 3, priced: 2, approved_sum: '9000.00', grades: { restored: 2, substandard: 1 } },
    { location: 'sold', name: 'Продана', total: 5, priced: 5, approved_sum: '21000.00', grades: { restored: 5 } },
    { location: 'production', name: 'Производство', total: 9, priced: 0, approved_sum: '0.00', grades: { none: 9 } },
  ],
  pending_prices: 2,
  sales: { count: 5, revenue: '21000.00', voided: 1, by_grade: [{ id: null, name: 'Восстановленная', count: 5, revenue: '21000.00' }], by_manager: [{ id: 5, name: 'Менеджер Пётр', count: 5, revenue: '21000.00' }] },
};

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

async function session(browser, role, perms, extra) {
  const ctx = await browser.newContext({ serviceWorkers: 'block', viewport: { width: 420, height: 1200 } });
  const page = await ctx.newPage();
  const errors = [], calls = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push('console: ' + m.text()); });
  await page.route('**/api/v1/**', async route => {
    const req = route.request(), u = new URL(req.url()), p = u.pathname.replace('/api/v1', '');
    calls.push({ method: req.method(), path: p, query: Object.fromEntries(u.searchParams) });
    if (p.startsWith('/export/')) return route.fulfill({ status: 200, contentType: 'application/octet-stream', headers: { 'Content-Disposition': 'attachment; filename="r.bin"' }, body: 'x' });
    let out;
    if (p === '/auth/me') out = { user: { id: 1, full_name: 'Тест', username: role, role }, permissions: perms, csrf_token: 'csrf' };
    else if (p === '/work-records/pending-count') out = { count: 0 };
    else if (p === '/prices/pending-count') out = { count: 2 };
    else if (p === '/work-types') out = { items: TYPES, total: 1, page: 1, per_page: 200 };
    else if (p === '/stats/warehouse') out = WAREHOUSE;
    else if (p === '/stats/summary') out = { counts: { doors: 10, repairs: 6, packings: 4, other_works: 0, operations: 10 }, money: { accrued: '5000.00', paid: '1000.00', debt: '4000.00', overpayment: '0.00' } };
    else if (p === '/stats/daily' || p === '/stats/work-types') out = { items: [] };
    else if (p === '/finance/balances') out = { items: [] };
    else if (p === '/payroll-runs') out = { items: [], total: 0, page: 1, per_page: 15 };
    else if (p === '/sales/managers') out = { items: [{ id: 5, full_name: 'Менеджер Пётр' }] };
    else if (p === '/sales') out = { items: [], total: 0, page: 1, per_page: 30, summary: { count: 0, revenue: '0.00' } };
    else if (p.startsWith('/work-records') && req.method() === 'GET') out = { items: [], total: 0, page: 1, per_page: 30, review_counts: { pending: 0, rejected: 0 } };
    else out = extra ? extra(p) : {};
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ success: true, data: out === undefined ? {} : out }) });
  });
  return { ctx, page, errors, calls };
}

(async () => {
  const srv = await serve(); const url = 'http://127.0.0.1:' + srv.address().port;
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  let ok = 0, failed = 0;
  const test = async (name, fn) => { try { await fn(); ok++; console.log('  ok  ' + name); } catch (e) { failed++; console.log('FAIL  ' + name + '\n      ' + (e.stack || e).split('\n').slice(0, 4).join('\n      ')); } };

  await test('главная директора: блок «Склад и продажи» с остатками, выручкой, менеджерами и ссылкой на цены', async () => {
    const { ctx, page, errors, calls } = await session(browser, 'director', DIRECTOR);
    await page.goto(url + '/#/home'); await page.waitForSelector('text=Склад и продажи');
    const txt = await page.textContent('main');
    for (const s of ['Главный склад', 'Малый склад', 'Продано дверей', 'Выручка', '21\u00a0000,00', 'Менеджер Пётр', 'Товарная: 4', 'Восстановленная: 2', 'Цен на утверждении', 'Отменённых продаж за период: 1']) assert.ok(txt.includes(s), 'нет «' + s + '»');
    assert.ok(!txt.includes('Производство'), 'производство в блоке не показывается');
    const c = calls.find(x => x.path === '/stats/warehouse'); assert.ok(c.query.period || c.query.date_from, JSON.stringify(c.query));
    await page.click('a.stat[href="#/prices"]'); await page.waitForFunction(() => location.hash === '#/prices');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('отчёты: наборы «Продажи» и «Остатки», PDF «Продажи» передают условия; остальные наборы их не получают', async () => {
    const { ctx, page, errors, calls } = await session(browser, 'director', DIRECTOR);
    await page.goto(url + '/#/reports'); await page.waitForSelector('text=Склад и продажи');
    const opts = await page.$$eval('select option', o => o.map(x => x.value));
    for (const v of ['sales', 'stock', 'stock-summary']) assert.ok(opts.includes(v), v);
    const card = page.locator('.card:has(h2:has-text("Склад и продажи"))');
    await card.locator('select').nth(0).selectOption('restored');
    await card.locator('select').nth(1).selectOption('5');
    await card.locator('select').nth(2).selectOption('all');
    await card.locator('select').nth(3).selectOption('small_warehouse');
    const ds = page.locator('.card:has(h2:has-text("Таблицы CSV")) select');
    const last = path => calls.filter(c => c.path === path).pop();
    await ds.selectOption('sales'); await page.click('button:has-text("Скачать CSV")'); await page.waitForTimeout(250);
    let q = last('/export/csv').query;
    assert.strictEqual(q.dataset, 'sales'); assert.strictEqual(q.grade, 'restored'); assert.strictEqual(q.seller_id, '5'); assert.strictEqual(q.status, 'all'); assert.ok(!('location' in q) || q.location === undefined);
    await ds.selectOption('stock'); await page.click('button:has-text("Скачать XLSX")'); await page.waitForTimeout(250);
    q = last('/export/xlsx').query;
    assert.strictEqual(q.dataset, 'stock'); assert.strictEqual(q.location, 'small_warehouse'); assert.strictEqual(q.grade, 'restored'); assert.ok(!('status' in q), 'для остатков статус продаж не передаётся');
    await ds.selectOption('payments'); await page.click('button:has-text("Скачать CSV")'); await page.waitForTimeout(250);
    q = last('/export/csv').query;
    assert.strictEqual(q.dataset, 'payments'); for (const k of ['status', 'grade', 'seller_id', 'location']) assert.ok(!(k in q), 'лишний параметр ' + k + ' для выплат');
    await page.click('button:has-text("Продажи") >> nth=0'); await page.waitForTimeout(250);
    const p = last('/export/pdf/sales'); assert.ok(p, 'PDF «Продажи» запрошен');
    assert.strictEqual(p.query.grade, 'restored'); assert.strictEqual(p.query.seller_id, '5'); assert.strictEqual(p.query.status, 'all');
    assert.ok(p.query.period || p.query.date_from, 'период передан');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('продажи директора: список менеджеров в фильтре, выбор менеджера уходит в запросе', async () => {
    const { ctx, page, errors, calls } = await session(browser, 'director', DIRECTOR);
    await page.goto(url + '/#/sales'); await page.waitForSelector('select[aria-label="Менеджер"] option:nth-child(2)', { state: 'attached' });
    await page.selectOption('select[aria-label="Менеджер"]', '5'); await page.waitForTimeout(250);
    assert.strictEqual(calls.filter(c => c.path === '/sales').pop().query.seller_id, '5');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await browser.close(); srv.close();
  console.log('\n' + ok + ' из ' + (ok + failed) + ' проверок пройдено');
  process.exit(failed ? 1 : 0);
})();
