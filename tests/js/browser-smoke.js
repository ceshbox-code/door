'use strict';
/* Проверка интерфейса склада, продаж и качества двери в настоящем браузере (Chromium) с имитацией API.
   Запуск:  PUBLIC_DIR=/путь/к/public node tests/js/browser-smoke.js
   Нужен пакет playwright (require('playwright')) и установленный Chromium. Сервер приложения и база не нужны:
   запросы /api/v1 перехватываются и обслуживаются заготовками ниже. Проверяется то, что видит и отправляет интерфейс. */
const http = require('http'), fs = require('fs'), path = require('path'), assert = require('assert');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const ROOT = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'));
const MIME = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.png': 'image/png', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.webmanifest': 'application/json' };

const PERMS = {
  manager: ['stock.view', 'prices.propose', 'sales.create', 'sales.void'],
  director: ['work.view_all', 'work.review', 'work_types.view', 'work_types.view_all', 'work_types.manage', 'rates.view', 'rates.manage', 'doors.view', 'doors.lookup', 'photos.view',
    'finance.view_all', 'finance.manage', 'stats.view', 'reports.export', 'doors.grade', 'stock.view', 'prices.approve', 'sales.view_all'],
  master: ['work.register', 'work.view_own', 'work_types.view', 'doors.lookup', 'finance.view_own'],
};
const DOOR = { id: 1, number: 'D-000001', grade: 'restored', grade_name: 'Восстановленная', location: 'small_warehouse', grade_set_at: '2026-12-01T10:00:00+00:00',
  price_state: 'approved', price_state_name: 'Утверждена', approved_price: '4500.00', approved_price_id: 7, pending_price: null, pending_price_id: null, reject_reason: null, can_sell: true };
const DOOR2 = { ...DOOR, id: 2, number: 'D-000002', grade: 'substandard', price_state: 'none', price_state_name: 'Нет цены', approved_price: null, approved_price_id: null, can_sell: false };
const TYPES = [
  { id: 1, name: 'Ремонт двери', unit: 'шт', category: 'repair', door_required: true, allow_multiple_per_door: false, requires_grade: true, is_active: true },
  { id: 2, name: 'Упаковка двери', unit: 'шт', category: 'packing', door_required: true, allow_multiple_per_door: false, requires_grade: false, is_active: true },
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

async function session(browser, base, role, state) {
  const ctx = await browser.newContext({ serviceWorkers: 'block', viewport: { width: 420, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  page.on('console', m => { if (m.type() === 'error' && !/Failed to load resource/.test(m.text())) errors.push('console: ' + m.text()); });
  const calls = state.calls = [];
  await page.route('**/api/v1/**', async route => {
    const req = route.request(), u = new URL(req.url()), p = u.pathname.replace('/api/v1', '');
    let body = null; try { body = req.postData() && req.headers()['content-type'] && req.headers()['content-type'].includes('json') ? JSON.parse(req.postData()) : req.postData(); } catch (e) { /* */ }
    calls.push({ method: req.method(), path: p, query: Object.fromEntries(u.searchParams), body, headers: req.headers() });
    const out = await state.handle(req.method(), p, u.searchParams, body, req);
    const status = out && out.__status || 200;
    if (out && out.__abort) return route.abort('failed');
    const payload = out && out.__error ? { success: false, error: out.__error } : { success: true, data: out === undefined ? {} : out };
    return route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(payload) });
  });
  state.me = { user: { id: role === 'manager' ? 5 : 1, full_name: 'Тест ' + role, username: role, role }, permissions: PERMS[role], csrf_token: 'csrf' };
  return { ctx, page, errors };
}

const base = (state, role) => async (m, p, q, body) => {
  if (p === '/auth/me') return state.me;
  if (p === '/work-records/pending-count') return { count: 0 };
  if (p === '/prices/pending-count') return { count: state.pending ?? 3 };
  if (p === '/work-types') return { items: TYPES, total: 2, page: 1, per_page: 200 };
  if (p.startsWith('/work-records') && m === 'GET') return { items: [], total: 0, page: 1, per_page: 30, review_counts: { pending: 0, rejected: 0 } };
  return state.extra ? state.extra(m, p, q, body) : undefined;
};

(async () => {
  const srv = await serve(); const url = 'http://127.0.0.1:' + srv.address().port;
  const browser = await chromium.launch({ args: ['--no-sandbox'] });
  const results = [];
  const test = async (name, fn) => { try { await fn(); results.push(['ok', name]); console.log('  ok  ' + name); } catch (e) { results.push(['FAIL', name, e]); console.log('FAIL  ' + name + '\n      ' + (e.stack || e).split('\n').slice(0, 4).join('\n      ')); } };

  // ---------------------------------------------------------------- менеджер
  await test('менеджер: меню содержит только главную, склад и продажи; чужие адреса ведут на главную', async () => {
    const st = {}; st.handle = base(st, 'manager');
    const { ctx, page, errors } = await session(browser, url, 'manager', st);
    await page.goto(url + '/#/doors'); await page.waitForSelector('nav.menu');
    const items = await page.$$eval('nav.menu a[data-p]', a => a.map(x => x.dataset.p));
    assert.deepStrictEqual(items, ['home', 'stock', 'sales', 'settings']);
    assert.strictEqual(await page.evaluate(() => location.hash), '#/home');
    await page.goto(url + '/#/finance'); await page.waitForSelector('nav.menu'); await page.waitForTimeout(200);
    assert.strictEqual(await page.evaluate(() => location.hash), '#/home');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('менеджер: список малого склада, продажа без поля цены, ключ идемпотентности при обрыве и ошибке', async () => {
    const st = { sells: 0 }; st.handle = base(st, 'manager');
    st.extra = (m, p, q, body) => {
      if (p === '/stock') return { items: [DOOR, DOOR2], total: 2, page: 1, per_page: 30, counts: [{ location: 'small_warehouse', grade: 'restored', count: 1 }, { location: 'small_warehouse', grade: 'substandard', count: 1 }] };
      if (p === '/sales' && m === 'POST') {
        st.sells++;
        if (st.sells === 1) return { __abort: true };                         // обрыв связи
        if (st.sells === 2) return { __status: 409, __error: { code: 'DOOR_ALREADY_SOLD', message: 'Эта дверь уже продана' } };
        return { id: 9, door_id: 1, door_number: 'D-000001', sale_price: '4500.00', payment_method: 'Наличные', buyer: null, is_active: true };
      }
    };
    const { ctx, page, errors } = await session(browser, url, 'manager', st);
    await page.goto(url + '/#/stock'); await page.waitForSelector('table.resp');
    const txt = await page.textContent('main');
    assert.ok(txt.includes('D-000001') && txt.includes('D-000002') && txt.includes('Утверждена') && txt.includes('Нет цены'));
    assert.ok(!(await page.$('select[aria-label="Склад"]')), 'менеджеру не показывается выбор склада');
    assert.ok(await page.$('button:has-text("Назначить цену")'));
    await page.click('tr:has-text("D-000001") button:has-text("Продать")');
    await page.waitForSelector('.sheet:has-text("Продажа двери D-000001")');
    assert.ok((await page.textContent('.sheet')).includes('4\u00a0500,00'));
    assert.ok(!(await page.$('.sheet input[name*=price i]')), 'поля цены в продаже нет');
    await page.click('.sheet button.big');                                   // 1: обрыв связи
    await page.waitForSelector('.sheet .alert.err'); await page.click('.sheet button.big');   // 2: ответ 409
    await page.waitForFunction(() => /уже продана/.test(document.querySelector('.sheet').textContent));
    await page.click('.sheet button.big');                                   // 3: успех
    await page.waitForSelector('.sheet .alert.ok');
    const posts = st.calls.filter(c => c.method === 'POST' && c.path === '/sales');
    assert.strictEqual(posts.length, 3);
    for (const c of posts) {
      assert.ok(c.headers['idempotency-key'], 'ключ идемпотентности обязателен');
      assert.ok(!('price' in c.body) && !('sale_price' in c.body), 'цена в запросе недопустима');
      assert.strictEqual(c.body.door_id, 1);
    }
    assert.strictEqual(posts[0].headers['idempotency-key'], posts[1].headers['idempotency-key'], 'после обрыва связи ключ тот же');
    assert.notStrictEqual(posts[1].headers['idempotency-key'], posts[2].headers['idempotency-key'], 'после ответа сервера — новый ключ');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('менеджер: назначение цены отправляет door_id и нормализованную цену; плохой ввод не уходит на сервер', async () => {
    const st = {}; st.handle = base(st, 'manager');
    st.extra = (m, p, q, body) => { if (p === '/stock') return { items: [DOOR2], total: 1, page: 1, per_page: 30, counts: [] }; if (p === '/prices' && m === 'POST') return { id: 3 }; };
    const { ctx, page, errors } = await session(browser, url, 'manager', st);
    await page.goto(url + '/#/stock'); await page.waitForSelector('table.resp');
    await page.click('button:has-text("Назначить цену")'); await page.waitForSelector('.sheet input[type=text]');
    await page.fill('.sheet input[type=text]', '0'); await page.click('.sheet button:has-text("Отправить директору")');
    await page.waitForSelector('.sheet .alert.err');
    assert.strictEqual(st.calls.filter(c => c.path === '/prices' && c.method === 'POST').length, 0);
    await page.fill('.sheet input[type=text]', ' 4 500,5 '); await page.click('.sheet button:has-text("Отправить директору")');
    await page.waitForFunction(() => !document.querySelector('.sheet'));
    const c = st.calls.find(x => x.path === '/prices' && x.method === 'POST');
    assert.deepStrictEqual(c.body, { door_id: 2, price: '4500.50' });
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('менеджер: «Мои продажи» — запрос с датами, отмена своей продажи требует причину', async () => {
    const st = {}; st.handle = base(st, 'manager');
    const sale = { id: 9, door_id: 1, door_number: 'D-000001', door_grade: 'restored', price_id: 7, sale_price: '4500.00', buyer: 'Иванов', payment_method: 'Наличные', comment: null, created_at: '2026-12-02T10:00:00+00:00', voided_at: null, void_reason: null, is_active: true };
    st.extra = (m, p) => { if (p === '/sales' && m === 'GET') return { items: [sale], total: 1, page: 1, per_page: 30, summary: { count: 1, revenue: '4500.00' } }; if (p === '/sales/9/void') return { ...sale, is_active: false }; };
    const { ctx, page, errors } = await session(browser, url, 'manager', st);
    await page.goto(url + '/#/sales'); await page.waitForSelector('table.resp');
    const get = st.calls.find(c => c.path === '/sales' && c.method === 'GET');
    assert.ok(/^\d{4}-\d{2}-\d{2}$/.test(get.query.date_from) && /^\d{4}-\d{2}-\d{2}$/.test(get.query.date_to) && !get.query.period, JSON.stringify(get.query));
    assert.ok((await page.textContent('main')).includes('4\u00a0500,00'));
    await page.click('tbody tr'); await page.waitForSelector('.sheet button.danger');
    assert.ok(!(await page.$('.sheet button:has-text("Карточка двери")')), 'проданная дверь менеджеру недоступна');
    await page.click('.sheet button.danger'); await page.waitForSelector('.sheet textarea');
    const top = page.locator('.modal').last();                               // поверх карточки продажи открыт диалог отмены
    await top.locator('button.danger:has-text("Отменить продажу")').click(); await top.locator('.alert.err').waitFor();
    assert.strictEqual(st.calls.filter(c => c.path === '/sales/9/void').length, 0);
    await top.locator('textarea').fill('Покупатель отказался'); await top.locator('button.danger:has-text("Отменить продажу")').click();
    await page.waitForFunction(() => !document.querySelector('.sheet'));
    assert.deepStrictEqual(st.calls.find(c => c.path === '/sales/9/void').body, { reason: 'Покупатель отказался' });
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  // ---------------------------------------------------------------- директор
  await test('директор: пункт «Утверждение цен» со значком, утверждение и отклонение цен', async () => {
    const st = { pending: 3 }; st.handle = base(st, 'director');
    const price = { id: 5, door_id: 2, door_number: 'D-000002', door_grade: 'substandard', door_location: 'small_warehouse', price: '3200.00', status: 'pending', status_name: 'На утверждении', proposed_at: '2026-12-02T09:00:00+00:00', reviewed_at: null, reject_reason: null, proposed_by_name: 'Менеджер Пётр', reviewed_by_name: null };
    st.extra = (m, p) => {
      if (p === '/prices' && m === 'GET') return { items: [price], total: 1, page: 1, per_page: 30 };
      if (p === '/prices/5/approve' || p === '/prices/5/reject') return { ...price, status: 'approved' };
      if (p === '/stats/summary') return { counts: {}, money: {} };
    };
    const { ctx, page, errors } = await session(browser, url, 'director', st);
    await page.goto(url + '/#/prices'); await page.waitForSelector('table.resp');
    await page.waitForSelector('nav.menu a[data-p="prices"] .count-badge');
    assert.strictEqual((await page.textContent('nav.menu a[data-p="prices"] .count-badge')).trim(), '3');
    const menu = await page.$$eval('nav.menu a[data-p]', a => a.map(x => x.dataset.p));
    assert.ok(menu.includes('prices') && menu.includes('stock') && menu.includes('sales'), menu.join());
    assert.strictEqual(st.calls.find(c => c.path === '/prices' && c.method === 'GET').query.status, 'pending');
    await page.click('button:has-text("Отклонить")'); await page.waitForSelector('.sheet textarea');
    await page.click('.sheet button.danger'); await page.waitForSelector('.sheet .alert.err');
    await page.fill('.sheet textarea', 'Слишком низкая цена'); await page.click('.sheet button.danger');
    await page.waitForFunction(() => !document.querySelector('.sheet'));
    assert.deepStrictEqual(st.calls.find(c => c.path === '/prices/5/reject').body, { reason: 'Слишком низкая цена' });
    await page.click('tbody button:has-text("Утвердить")');
    await page.waitForFunction(() => true); await page.waitForTimeout(150);
    assert.ok(st.calls.some(c => c.path === '/prices/5/approve' && c.method === 'POST'));
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('директор: склад показывает все склады, изменение качества двери требует причину', async () => {
    const st = {}; st.handle = base(st, 'director');
    const card = { ...DOOR, prices: [], movements: [{ from_location: 'production', to_location: 'small_warehouse', from_grade: null, to_grade: 'restored', source: 'work_accept', created_at: '2026-12-01T10:00:00+00:00', reason: null, created_by_name: 'Директор' }], photos: [{ id: 11, work_type_name: 'Ремонт двери', created_at: '2026-12-01T09:00:00+00:00', url: '/api/v1/photos/11', original_url: '/api/v1/photos/11?variant=original' }] };
    st.extra = (m, p) => {
      if (p === '/stock') return { items: [DOOR], total: 1, page: 1, per_page: 30, counts: [{ location: 'main_warehouse', grade: 'commercial', count: 4 }, { location: 'small_warehouse', grade: 'restored', count: 1 }, { location: 'sold', grade: 'restored', count: 2 }] };
      if (p === '/stock/doors/1') return card;
      if (p === '/doors/1/grade') return { id: 1 };
    };
    const { ctx, page, errors } = await session(browser, url, 'director', st);
    await page.goto(url + '/#/stock'); await page.waitForSelector('table.resp');
    assert.ok(await page.$('select[aria-label="Склад"]'), 'у директора есть выбор склада');
    await page.selectOption('select[aria-label="Склад"]', 'sold'); await page.waitForTimeout(150);
    assert.strictEqual(st.calls.filter(c => c.path === '/stock').pop().query.location, 'sold');
    await page.click('tbody tr'); await page.waitForSelector('.sheet:has-text("История цен")');
    assert.ok((await page.textContent('.sheet')).includes('Приёмка работы'));
    await page.click('.sheet button:has-text("Изменить качество")'); await page.waitForSelector('.sheet select');
    await page.selectOption('.sheet select', 'commercial');
    await page.click('.sheet button:has-text("Изменить качество") >> nth=-1'); await page.waitForSelector('.sheet .alert.err');
    assert.strictEqual(st.calls.filter(c => c.path === '/doors/1/grade').length, 0);
    await page.fill('.sheet textarea', 'Ошибка оценки мастера'); await page.click('.sheet button:has-text("Изменить качество") >> nth=-1');
    await page.waitForTimeout(200);
    assert.deepStrictEqual(st.calls.find(c => c.path === '/doors/1/grade').body, { grade: 'commercial', reason: 'Ошибка оценки мастера' });
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('директор: справочник видов работ — флажок «Требует оценки качества» уходит в запросе', async () => {
    const st = {}; st.handle = base(st, 'director');
    st.extra = (m, p) => { if (p === '/work-types/2' && m === 'PATCH') return TYPES[1]; };
    const { ctx, page, errors } = await session(browser, url, 'director', st);
    await page.goto(url + '/#/work-types'); await page.waitForSelector('table.resp');
    assert.ok((await page.textContent('main')).includes('требуется'));
    await page.click('tbody tr:has-text("Упаковка двери")'); await page.waitForSelector('.sheet');
    await page.check('.sheet label:has-text("Требует оценки качества") input'); await page.click('.sheet button:has-text("Сохранить")');
    await page.waitForTimeout(200);
    assert.deepStrictEqual(st.calls.find(c => c.path === '/work-types/2' && c.method === 'PATCH').body, { requires_grade: true });
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  // ---------------------------------------------------------------- мастер
  await test('мастер: качество обязательно для ремонта, не показывается для упаковки и уходит в запросе', async () => {
    const st = {}; st.handle = base(st, 'master');
    st.extra = (m, p) => { if (p === '/work-records' && m === 'POST') return { id: 1, door: { id: 1, number: 'D-000001' }, work_type: { name: 'Ремонт двери' }, quantity: '1.000', unit: 'шт', total_amount: '500.00', completed_at: '2026-12-02T10:00:00+00:00', user: { full_name: 'Тест' } }; };
    const { ctx, page, errors } = await session(browser, url, 'master', st);
    await page.goto(url + '/#/register'); await page.waitForSelector('.work-row');
    const gradeBox = page.locator('.work-row select[id^="g"]');
    assert.ok(await gradeBox.isVisible(), 'для ремонта поле качества видно');
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
    await page.setInputFiles('.work-row input[accept*="webp"]', { name: 'a.png', mimeType: 'image/png', buffer: png });
    await page.click('button:has-text("Зарегистрировать")'); await page.waitForSelector('.work-row .alert.err');
    assert.ok((await page.textContent('.work-row')).includes('Выберите качество двери'));
    assert.strictEqual(st.calls.filter(c => c.path === '/work-records' && c.method === 'POST').length, 0, 'без качества запрос не уходит');
    await page.selectOption('.work-row select[id^="g"]', 'restored');
    await page.click('button:has-text("Зарегистрировать")'); await page.waitForTimeout(500);
    const post = st.calls.find(c => c.path === '/work-records' && c.method === 'POST');
    assert.ok(post, 'запрос регистрации отправлен');
    assert.ok(/name="door_grade"\r\n\r\nrestored/.test(post.body), 'door_grade в multipart');
    // упаковка: поле скрыто
    await page.goto(url + '/#/home'); await page.goto(url + '/#/register'); await page.waitForSelector('.work-row');
    await page.selectOption('.work-row select[id^="wt"]', '2');
    assert.ok(!(await page.locator('.work-row select[id^="g"]').isVisible()), 'для упаковки поле качества скрыто');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await test('мастер без связи: черновик хранит качество двери и отправляет его после восстановления связи', async () => {
    const st = {}; st.handle = base(st, 'master');
    st.extra = (m, p) => { if (p === '/work-records' && m === 'POST') return { id: 2, door: { id: 3, number: 'D-000003' }, work_type: { name: 'Ремонт двери' }, quantity: '1.000', unit: 'шт', total_amount: '500.00', completed_at: '2026-12-02T10:00:00+00:00', user: { full_name: 'Тест' } }; };
    const { ctx, page, errors } = await session(browser, url, 'master', st);
    await page.goto(url + '/#/register'); await page.waitForSelector('.work-row');
    const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64');
    await page.setInputFiles('.work-row input[accept*="webp"]', { name: 'a.png', mimeType: 'image/png', buffer: png });
    await page.selectOption('.work-row select[id^="g"]', 'substandard');
    await ctx.setOffline(true); await page.waitForTimeout(200);
    await page.click('button:has-text("Зарегистрировать")'); await page.waitForSelector('#saved-offline');
    assert.strictEqual(st.calls.filter(c => c.path === '/work-records' && c.method === 'POST').length, 0, 'без связи запрос не уходит');
    await ctx.setOffline(false);
    for (let i = 0; i < 40 && !st.calls.some(c => c.path === '/work-records' && c.method === 'POST'); i++) { await page.waitForTimeout(250); await page.evaluate(() => window.dispatchEvent(new Event('door-drafts-retry'))); }
    const post = st.calls.find(c => c.path === '/work-records' && c.method === 'POST');
    assert.ok(post, 'черновик отправлен после восстановления связи');
    assert.ok(/name="door_grade"\r\n\r\nsubstandard/.test(post.body), 'door_grade в отправленном черновике');
    assert.deepStrictEqual(errors, []); await ctx.close();
  });

  await browser.close(); srv.close();
  const failed = results.filter(r => r[0] === 'FAIL').length;
  console.log('\n' + (results.length - failed) + ' из ' + results.length + ' проверок пройдено');
  process.exit(failed ? 1 : 0);
})();
