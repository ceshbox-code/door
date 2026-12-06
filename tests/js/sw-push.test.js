'use strict';
/* Обработчики push и нажатия на уведомление в service worker (ТЗ 2.3). Запуск: node tests/js/sw-push.test.js (без зависимостей).
   sw.js выполняется в изолированном контексте с имитацией API service worker. Файл берётся из PUBLIC_DIR или ../../public. */
const assert = require('assert'), fs = require('fs'), path = require('path'), vm = require('vm');
const file = path.resolve(process.env.PUBLIC_DIR || path.join(__dirname, '../../public'), 'sw.js');
let n = 0;
const eq = (a, b) => assert.strictEqual(JSON.stringify(a), JSON.stringify(b));      // объекты из изолированного контекста имеют другие прототипы: сравниваем как JSON
const t = async (name, fn) => { await fn(); n++; console.log('  ok  ' + name); };

function load(opts) {
  opts = opts || {};
  const handlers = {}, shown = [], badge = [], opened = [], posted = [];
  const clientsList = (opts.clients || []).map(c => ({ visibilityState: c.visible ? 'visible' : 'hidden', focus: async () => { posted.push('focus'); }, postMessage: m => posted.push(m) }));
  const self = {
    addEventListener: (type, fn) => { handlers[type] = fn; },
    skipWaiting() {}, location: { origin: 'http://x.test' },
    registration: { showNotification: async (title, o) => { shown.push({ title, o }); } },
    clients: { matchAll: async () => clientsList, claim: async () => {}, openWindow: async u => { opened.push(u); } },
    navigator: { userAgent: opts.ua || 'Mozilla/5.0 (Windows NT 10.0) Chrome/150', setAppBadge: async x => { badge.push(x); }, clearAppBadge: async () => { badge.push(0); } },
  };
  const ctx = vm.createContext({ self, location: self.location, URL, Request: function () {}, Response: function () {}, caches: {}, fetch: async () => ({}), Promise, console });
  vm.runInContext(fs.readFileSync(file, 'utf8'), ctx, { filename: 'sw.js' });
  const fire = async (type, ev) => { const waits = []; ev.waitUntil = p => waits.push(p); handlers[type](ev); await Promise.all(waits); };
  return { handlers, shown, badge, opened, posted, fire };
}
const pushEv = obj => ({ data: { json: () => { if (obj === 'BAD') throw new Error('bad'); return obj; }, text: () => 'сырой текст' } });

(async () => {
  await t('push: показывает уведомление с текстом и адресом перехода, обновляет число на иконке', async () => {
    const sw = load();
    await sw.fire('push', pushEv({ title: 'Работа сдана', body: 'Иван: Ремонт, D-1', url: '#/review', tag: 'door-n5', unread: 3 }));
    assert.strictEqual(sw.shown.length, 1);
    assert.strictEqual(sw.shown[0].title, 'Работа сдана');
    assert.strictEqual(sw.shown[0].o.body, 'Иван: Ремонт, D-1');
    assert.strictEqual(sw.shown[0].o.tag, 'door-n5');
    eq(sw.shown[0].o.data, { url: '#/review' });
    assert.ok(/apple-touch-icon/.test(sw.shown[0].o.icon));
    eq(sw.badge, [3]);
  });
  await t('push: ноль непрочитанных снимает число с иконки', async () => {
    const sw = load(); await sw.fire('push', pushEv({ title: 'x', unread: 0 })); eq(sw.badge, [0]);
  });
  await t('push: без адреса — переход на экран уведомлений; без заголовка — «Дверь»; нечитаемое сообщение не ломает обработчик', async () => {
    const sw = load();
    await sw.fire('push', pushEv({ body: 'b' })); assert.strictEqual(sw.shown[0].title, 'Дверь'); assert.strictEqual(sw.shown[0].o.data.url, '#/notifications');
    await sw.fire('push', pushEv('BAD')); assert.strictEqual(sw.shown[1].title, 'Дверь'); assert.strictEqual(sw.shown[1].o.body, 'сырой текст');
  });
  await t('push при открытом видимом окне: уведомление не дублируется, окно получает сигнал обновить счётчик', async () => {
    const sw = load({ clients: [{ visible: true }] });
    await sw.fire('push', pushEv({ title: 'x', unread: 2 }));
    assert.strictEqual(sw.shown.length, 0); eq(sw.posted, [{ type: 'door-push' }]); eq(sw.badge, [2]);
  });
  await t('push на устройствах Apple показывается всегда (требование браузера), даже при открытом окне', async () => {
    const sw = load({ clients: [{ visible: true }], ua: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X)' });
    await sw.fire('push', pushEv({ title: 'x' })); assert.strictEqual(sw.shown.length, 1);
  });
  await t('push при свёрнутом окне: уведомление показывается', async () => {
    const sw = load({ clients: [{ visible: false }] }); await sw.fire('push', pushEv({ title: 'x' })); assert.strictEqual(sw.shown.length, 1);
  });
  await t('нажатие: уведомление закрывается; открытое окно получает фокус и адрес перехода', async () => {
    const sw = load({ clients: [{ visible: false }] }); let closed = false;
    await sw.fire('notificationclick', { notification: { close: () => { closed = true; }, data: { url: '#/prices' } } });
    assert.ok(closed); eq(sw.posted, ['focus', { type: 'door-open', url: '#/prices' }]); assert.strictEqual(sw.opened.length, 0);
  });
  await t('нажатие, когда приложение закрыто: открывается окно на нужном разделе', async () => {
    const sw = load();
    await sw.fire('notificationclick', { notification: { close() {}, data: { url: '#/review' } } }); eq(sw.opened, ['/#/review']);
    await sw.fire('notificationclick', { notification: { close() {}, data: {} } }); assert.strictEqual(sw.opened[1], '/#/notifications');
  });
  console.log('\n' + n + ' проверок пройдено');
})().catch(e => { console.error('FAIL', e.stack || e); process.exit(1); });
