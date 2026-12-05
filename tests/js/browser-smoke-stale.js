'use strict';
/* Самовосстановление при смеси старых и новых файлов приложения (релиз 2.3.1) в Chromium.
   Запуск:  PUBLIC_DIR=/путь/к/public STALE_INDEX=/путь/к/старому/index.html node tests/js/browser-smoke-stale.js
   STALE_INDEX — index.html старой версии без скрипта склада (из присланного public.zip); без него проверка «старого index» пропускается. */
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const ROOT = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'));
const STALE_INDEX = process.env.STALE_INDEX;
const MIME = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.webmanifest': 'application/json' };
const MANAGER = ['stock.view', 'prices.propose', 'sales.create', 'sales.void'];

function server(mode) {
  const hits = { index: 0, stock: 0 };
  const srv = http.createServer((req, res) => {
    const u = new URL(req.url, 'http://x');
    if (u.pathname.startsWith('/api/v1/')) {
      const p = u.pathname.replace('/api/v1', '');
      const data = p === '/auth/me' ? { user: { id: 5, full_name: 'Менеджер', username: 'm', role: 'manager' }, permissions: MANAGER, csrf_token: 'c' }
        : p === '/stock' ? { items: [], total: 0, page: 1, per_page: 30, counts: [] } : { items: [], count: 0 };
      res.writeHead(200, { 'Content-Type': 'application/json' }); return res.end(JSON.stringify({ success: true, data }));
    }
    const rel = u.pathname === '/' ? '/index.html' : u.pathname;
    if (rel === '/index.html') hits.index++;
    if (/\/js\/stock(-logic)?\.js$/.test(rel)) {
      hits.stock++;
      const dest = req.headers['sec-fetch-dest'] || '';
      if (mode === 'no-stock') { res.writeHead(404); return res.end('nf'); }
      if (mode === 'script-blocked' && dest === 'script') { res.writeHead(404); return res.end('nf'); }            // запрос <script> по адресу блокируется, fetch проходит
      if (mode === 'plain-url-blocked' && !u.searchParams.has('r') && !u.searchParams.has('t')) { res.writeHead(404); return res.end('nf'); }   // «испорченный» кэш или фильтр по обычному адресу
    }
    const f = (rel === '/index.html' && mode === 'stale-index') ? STALE_INDEX : path.join(ROOT, rel);
    if (!f || !fs.existsSync(f) || fs.statSync(f).isDirectory()) { res.writeHead(404); return res.end('nf'); }
    res.writeHead(200, { 'Content-Type': MIME[path.extname(f)] || 'application/octet-stream', 'Cache-Control': 'no-store' }); fs.createReadStream(f).pipe(res);
  });
  return new Promise(r => srv.listen(0, '127.0.0.1', () => r({ srv, url: 'http://127.0.0.1:' + srv.address().port, hits })));
}

(async () => {
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  let ok = 0, failed = 0, skipped = 0;
  const test = async (name, fn, skip) => {
    if (skip) { skipped++; console.log(' skip  ' + name); return; }
    try { await fn(); ok++; console.log('  ok  ' + name); } catch (e) { failed++; console.log('FAIL  ' + name + '\n      ' + (e.stack || e).split('\n').slice(0, 4).join('\n      ')); }
  };
  const open = async mode => {
    const s = await server(mode);
    const ctx = await browser.newContext({ serviceWorkers: 'block', viewport: { width: 390, height: 780 } });
    const page = await ctx.newPage(); const errors = []; let navs = 0;
    page.on('pageerror', e => errors.push(e.message)); page.on('framenavigated', f => { if (f === page.mainFrame()) navs++; });
    return { ...s, ctx, page, errors, navs: () => navs, close: async () => { await ctx.close(); s.srv.close(); } };
  };

  await test('свежая установка: экран склада открывается без перезагрузок и без карточки обновления', async () => {
    const s = await open('fresh'); await s.page.goto(s.url + '/#/stock'); await s.page.waitForSelector('table.resp, p.muted:has-text("Дверей по этим условиям нет")');
    assert.ok(!(await s.page.$('text=Нужно обновить приложение'))); assert.strictEqual(s.navs(), 1); assert.deepStrictEqual(s.errors, []); await s.close();
  });

  await test('старый index.html без скрипта склада (меню новое): модуль докачивается, ошибки нет', async () => {
    const s = await open('stale-index'); await s.page.goto(s.url + '/#/stock');
    await s.page.waitForSelector('p.muted:has-text("Дверей по этим условиям нет")', { timeout: 10000 });
    assert.ok(!(await s.page.$('text=браузер показывает старую версию'))); assert.strictEqual(s.navs(), 1, 'перезагрузка не понадобилась');
    assert.ok(await s.page.evaluate(() => typeof Views.stock === 'function' && typeof Views.sales === 'function' && typeof Views.prices === 'function'));
    await s.page.goto(s.url + '/#/sales'); await s.page.waitForSelector('h1:has-text("Мои продажи")');
    assert.deepStrictEqual(s.errors.filter(e => !/Failed to load/.test(e)), []); await s.close();
  }, !STALE_INDEX);

  await test('модуль недоступен: одна автоматическая перезагрузка с очисткой кэша, затем карточка с кнопкой (без цикла)', async () => {
    const s = await open('no-stock'); await s.page.goto(s.url + '/#/stock');
    await s.page.waitForSelector('text=Нужно обновить приложение', { timeout: 15000 });
    assert.strictEqual(s.navs(), 2, 'ровно одна автоматическая перезагрузка, получено ' + s.navs());
    const txt = await s.page.textContent('main'); assert.ok(txt.includes('Обновить приложение') && txt.includes('stock'));
    assert.ok(/stock\.js: HTTP 404/.test(txt) && /views\.js: HTTP 200/.test(txt), 'в карточке есть диагностика: ' + txt.slice(-300));
    assert.ok(/service worker:/.test(txt));
    assert.ok(!txt.includes('Ctrl+F5'));
    const before = s.hits.index;
    await Promise.all([s.page.waitForNavigation(), s.page.click('button:has-text("Обновить приложение")')]);     // кнопка перезагружает страницу
    await s.page.waitForSelector('text=Нужно обновить приложение'); assert.ok(s.hits.index > before);
    await s.close();
  });

  await test('запрос <script> к stock.js блокируется (как фильтр или кэш на телефоне): модуль грузится текстом через fetch, карточки нет', async () => {
    const s = await open('script-blocked'); await s.page.goto(s.url + '/#/sales');
    await s.page.waitForSelector('h1:has-text("Мои продажи")', { timeout: 15000 });
    assert.ok(!(await s.page.$('text=Нужно обновить приложение'))); assert.strictEqual(s.navs(), 1, 'без перезагрузки');
    assert.ok(await s.page.evaluate(() => typeof Views.stock === 'function' && typeof Views.sales === 'function'));
    assert.deepStrictEqual(s.errors, []); await s.close();
  });

  await test('обычный адрес stock.js не отвечает, адрес с обходом кэша отвечает: модуль загружается вторым способом', async () => {
    const s = await open('plain-url-blocked'); await s.page.goto(s.url + '/#/stock');
    await s.page.waitForSelector('p.muted:has-text("Дверей по этим условиям нет")', { timeout: 15000 });
    assert.strictEqual(s.navs(), 1); assert.deepStrictEqual(s.errors.filter(e => !/Failed to load/.test(e)), []); await s.close();
  });

  await test('защита от цикла: пока метка сессии свежая, автоматической перезагрузки нет', async () => {
    const s = await open('no-stock'); await s.page.addInitScript(() => sessionStorage.setItem('door-selfheal', String(Date.now())));
    await s.page.goto(s.url + '/#/stock'); await s.page.waitForSelector('text=Нужно обновить приложение', { timeout: 10000 }); await s.page.waitForTimeout(800);
    assert.strictEqual(s.navs(), 1); await s.close();
  });

  await browser.close();
  console.log('\n' + ok + ' из ' + (ok + failed) + ' проверок пройдено' + (skipped ? ', пропущено: ' + skipped : ''));
  process.exit(failed ? 1 : 0);
})();
